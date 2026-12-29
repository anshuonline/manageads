<?php
// ============================================================
// GanaTube Badges API
// User endpoints (auth required): my_badges, set_visibility
// Public endpoints: public_badges
// Admin endpoints (gtanalytic pwd): admin_overview, admin_search_users,
//   admin_create_badge, admin_update_badge, admin_delete_badge,
//   admin_assign_badge, admin_remove_badge, admin_sync_auto
// ============================================================
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

$action = $_GET['action'] ?? '';
if ($action !== 'public_badges') {
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Pragma: no-cache");
    header("Expires: 0");
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/firebase_auth.php';
require_once __DIR__ . '/badge_helpers.php';

$conn->set_charset("utf8mb4");
@$conn->query("SET time_zone = '+05:30'");
gt_badge_ensure_schema($conn);

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput ?: '', true);
if (!is_array($data)) {
    $data = [];
}

function badge_respond(int $code, array $payload): void {
    http_response_code($code);
    echo json_encode($payload);
    exit();
}

function badge_clean_str($val, int $max): string {
    $s = trim((string)($val ?? ''));
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    return substr($s, 0, $max);
}

function badge_slugify(string $raw): string {
    $s = strtolower(trim($raw));
    $s = preg_replace('/[^a-z0-9_]+/', '_', $s);
    $s = trim((string)$s, '_');
    return substr($s ?: ('badge_' . time()), 0, 60);
}

function badge_require_admin(mysqli $conn, array $data): bool {
    $pwd = trim((string)($_GET['pwd'] ?? ($data['pwd'] ?? '')));
    if ($pwd === '') badge_respond(401, ['status' => 'error', 'message' => 'Admin password required.']);
    $md5 = md5($pwd);
    $sha1 = sha1($pwd);
    $sha256 = hash('sha256', $pwd);

    $stmt = @$conn->prepare("SELECT id FROM admin_settings WHERE password_hash IN (?, ?, ?, ?) LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("ssss", $pwd, $md5, $sha1, $sha256);
        $stmt->execute();
        $ok = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($ok) return true;
    }
    $resBcrypt = @$conn->query("SELECT password_hash FROM admin_settings WHERE password_hash LIKE '\$2%' OR password_hash LIKE '\$argon%'");
    if ($resBcrypt) {
        while ($r = $resBcrypt->fetch_assoc()) {
            if (password_verify($pwd, $r['password_hash'])) return true;
        }
    }
    $kStmt = @$conn->prepare("SELECT id FROM gtanalytic_access_keys WHERE is_active = 1 AND password_hash IN (?, ?, ?, ?) LIMIT 1");
    if ($kStmt) {
        $kStmt->bind_param("ssss", $pwd, $md5, $sha1, $sha256);
        $kStmt->execute();
        $ok = $kStmt->get_result()->num_rows > 0;
        $kStmt->close();
        if ($ok) return true;
    }
    $kBcrypt = @$conn->query("SELECT password_hash FROM gtanalytic_access_keys WHERE is_active = 1 AND (password_hash LIKE '\$2%' OR password_hash LIKE '\$argon%')");
    if ($kBcrypt) {
        while ($r = $kBcrypt->fetch_assoc()) {
            if (password_verify($pwd, $r['password_hash'])) return true;
        }
    }
    badge_respond(403, ['status' => 'error', 'message' => 'Unauthorized admin credentials.']);
    return false;
}

// ── PUBLIC: list active badge definitions (CF edge cached) ──
if ($action === 'public_badges' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Cache-Control: public, max-age=180, s-maxage=300, stale-while-revalidate=60");
    header("CDN-Cache-Control: max-age=300");

    $list = [];
    $res = @$conn->query("SELECT * FROM gt_badges WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $list[] = gt_badge_public_shape($row);
        }
    }
    badge_respond(200, ['status' => 'success', 'badges' => $list]);
}

// ── USER: get my earned badges & active equipped badge ───────
if ($action === 'my_badges' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $authUser = gtRequireAuthUser($conn);
    $resolved = gt_badge_resolve_for_email($conn, $authUser['email']);
    badge_respond(200, [
        'status' => 'success',
        'badges' => $resolved['badges'],
        'active_badge' => $resolved['active_badge'],
        'global_rank' => $resolved['global_rank'],
        'total_plays' => $resolved['total_plays'],
    ]);
}

// ── USER: equip or hide/remove own badge (profile & chat) ───
if ($action === 'set_visibility' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $authUser = gtRequireAuthUser($conn);
    $emailLower = strtolower(trim($authUser['email']));
    $mode = trim((string)($data['mode'] ?? '')); // 'equip' | 'hide' | 'hide_all'
    $badgeId = (int)($data['badge_id'] ?? 0);

    if (!in_array($mode, ['equip', 'hide', 'hide_all'], true)) {
        badge_respond(400, ['status' => 'error', 'message' => 'Invalid mode.']);
    }

    // Resolve current earned badges to verify user actually owns the badge & isn't revoked
    $resolved = gt_badge_resolve_for_email($conn, $emailLower);
    $earnedById = [];
    foreach ($resolved['badges'] as $b) {
        $earnedById[(int)$b['id']] = $b;
    }

    if ($mode === 'hide_all') {
        foreach ($earnedById as $bId => $b) {
            $src = ($b['source'] === 'manual') ? 'manual' : 'auto';
            $stmt = $conn->prepare("INSERT INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by)
                                    VALUES (?, ?, ?, 0, 1, 0, 'system')
                                    ON DUPLICATE KEY UPDATE is_hidden_by_user = 1, is_equipped = 0");
            if ($stmt) {
                $stmt->bind_param("sis", $emailLower, $bId, $src);
                $stmt->execute();
                $stmt->close();
            }
        }
    } elseif ($mode === 'hide') {
        if ($badgeId <= 0 || !isset($earnedById[$badgeId])) {
            badge_respond(404, ['status' => 'error', 'message' => 'Badge not found on your account.']);
        }
        $src = ($earnedById[$badgeId]['source'] === 'manual') ? 'manual' : 'auto';
        $stmt = $conn->prepare("INSERT INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by)
                                VALUES (?, ?, ?, 0, 1, 0, 'system')
                                ON DUPLICATE KEY UPDATE is_hidden_by_user = 1, is_equipped = 0");
        if ($stmt) {
            $stmt->bind_param("sis", $emailLower, $badgeId, $src);
            $stmt->execute();
            $stmt->close();
        }
    } elseif ($mode === 'equip') {
        if ($badgeId <= 0 || !isset($earnedById[$badgeId])) {
            badge_respond(403, ['status' => 'error', 'message' => 'You do not have this badge (or it was removed by an admin).']);
        }
        // Unequip other badges for this user so exactly one active badge displays cleanly in chat
        $uOther = $conn->prepare("UPDATE gt_user_badges SET is_equipped = 0 WHERE LOWER(user_email) = ? AND badge_id != ?");
        if ($uOther) {
            $uOther->bind_param("si", $emailLower, $badgeId);
            $uOther->execute();
            $uOther->close();
        }
        // Ensure any other auto-earned badges without a row also don't steal priority by sort_order
        foreach ($earnedById as $otherId => $ob) {
            if ($otherId === $badgeId) continue;
            $oSrc = ($ob['source'] === 'manual') ? 'manual' : 'auto';
            $oHidden = !empty($ob['is_hidden']) ? 1 : 0;
            $oStmt = $conn->prepare("INSERT INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by)
                                     VALUES (?, ?, ?, 0, ?, 0, 'system')
                                     ON DUPLICATE KEY UPDATE is_equipped = 0");
            if ($oStmt) {
                $oStmt->bind_param("sisi", $emailLower, $otherId, $oSrc, $oHidden);
                $oStmt->execute();
                $oStmt->close();
            }
        }
        $src = ($earnedById[$badgeId]['source'] === 'manual') ? 'manual' : 'auto';
        $stmt = $conn->prepare("INSERT INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by)
                                VALUES (?, ?, ?, 0, 0, 1, 'system')
                                ON DUPLICATE KEY UPDATE is_hidden_by_user = 0, is_equipped = 1");
        if ($stmt) {
            $stmt->bind_param("sis", $emailLower, $badgeId, $src);
            $stmt->execute();
            $stmt->close();
        }
    }

    gt_badge_invalidate_cache();
    $fresh = gt_badge_resolve_for_email($conn, $emailLower);
    badge_respond(200, [
        'status' => 'success',
        'badges' => $fresh['badges'],
        'active_badge' => $fresh['active_badge'],
        'global_rank' => $fresh['global_rank'],
        'total_plays' => $fresh['total_plays'],
    ]);
}

// ── ADMIN: overview (all badges, stats, top 50, assignments) ─
if ($action === 'admin_overview' && ($_SERVER['REQUEST_METHOD'] === 'GET' || $_SERVER['REQUEST_METHOD'] === 'POST')) {
    badge_require_admin($conn, $data);

    $badges = [];
    $maxLimit = 50;
    $bRes = @$conn->query("SELECT * FROM gt_badges ORDER BY sort_order ASC, id ASC");
    if ($bRes) {
        while ($row = $bRes->fetch_assoc()) {
            $bId = (int)$row['id'];
            $rLim = $row['rank_limit'] !== null ? (int)$row['rank_limit'] : 0;
            if ($row['badge_type'] === 'auto_rank' && $rLim > $maxLimit) {
                $maxLimit = min(200, $rLim);
            }
            $rowStyle = gt_badge_row_style($row);
            $badges[$bId] = [
                'id' => $bId,
                'slug' => (string)$row['slug'],
                'name' => (string)$row['name'],
                'short_label' => (string)$row['short_label'],
                'description' => (string)($row['description'] ?? ''),
                'icon' => $rowStyle['icon'],
                'animation' => $rowStyle['animation'],
                'color2' => $rowStyle['color2'] ?? '',
                'icon_color' => $rowStyle['icon_color'] ?? '',
                'text_color' => $rowStyle['text_color'] ?? '',
                'color' => (string)($row['color'] ?? '#F50919'),
                'bg_color' => (string)($row['bg_color'] ?? 'rgba(245, 9, 25, 0.14)'),
                'badge_type' => (string)($row['badge_type'] ?? 'manual'),
                'rank_year' => $row['rank_year'] !== null ? (int)$row['rank_year'] : null,
                'rank_limit' => $row['rank_limit'] !== null ? (int)$row['rank_limit'] : null,
                'is_active' => (int)($row['is_active'] ?? 1) === 1,
                'sort_order' => (int)($row['sort_order'] ?? 0),
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'auto_count' => 0,
                'manual_count' => 0,
                'revoked_count' => 0,
                'hidden_count' => 0,
                'active_count' => 0,
            ];
        }
    }

    $ranking = gt_badge_get_global_ranking($conn, $maxLimit);

    // Fetch all explicit gt_user_badges rows joined with user_profiles
    $ubByBadgeAndEmail = [];
    $assignments = [];
    $aRes = @$conn->query("SELECT ub.id, ub.user_email, ub.badge_id, ub.source, ub.is_revoked, ub.is_hidden_by_user, ub.is_equipped,
                                  ub.assigned_by, ub.note, ub.created_at, ub.updated_at,
                                  up.display_name, up.photo_url, COALESCE(up.total_plays, 0) AS total_plays
                           FROM gt_user_badges ub
                           LEFT JOIN user_profiles up ON LOWER(up.email) = LOWER(ub.user_email)
                           ORDER BY ub.updated_at DESC
                           LIMIT 500");
    if ($aRes) {
        while ($r = $aRes->fetch_assoc()) {
            $bId = (int)$r['badge_id'];
            $em = strtolower(trim((string)($r['user_email'] ?? '')));
            $ubByBadgeAndEmail[$bId][$em] = $r;
            if (isset($badges[$bId])) {
                $isRev = (int)$r['is_revoked'] === 1;
                $isHid = (int)$r['is_hidden_by_user'] === 1;
                if ($isRev) {
                    $badges[$bId]['revoked_count']++;
                } elseif ($r['source'] === 'manual') {
                    $badges[$bId]['manual_count']++;
                }
                if (!$isRev && $isHid) {
                    $badges[$bId]['hidden_count']++;
                }
            }
            $assignments[] = [
                'id' => (int)$r['id'],
                'user_email' => $em,
                'display_name' => $r['display_name'] ?: explode('@', $em)[0],
                'photo_url' => $r['photo_url'] ?: null,
                'total_plays' => (int)($r['total_plays'] ?? 0),
                'rank' => isset($ranking[$em]) ? (int)$ranking[$em]['rank'] : null,
                'badge_id' => $bId,
                'badge_name' => $badges[$bId]['name'] ?? 'Badge',
                'badge_short_label' => $badges[$bId]['short_label'] ?? '',
                'badge_icon' => $badges[$bId]['icon'] ?? 'trophy',
                'badge_animation' => $badges[$bId]['animation'] ?? 'none',
                'badge_color2' => $badges[$bId]['color2'] ?? '',
                'badge_icon_color' => $badges[$bId]['icon_color'] ?? '',
                'badge_text_color' => $badges[$bId]['text_color'] ?? '',
                'badge_color' => $badges[$bId]['color'] ?? '#F50919',
                'source' => (string)$r['source'],
                'is_revoked' => (int)$r['is_revoked'] === 1,
                'is_hidden_by_user' => (int)$r['is_hidden_by_user'] === 1,
                'is_equipped' => (int)$r['is_equipped'] === 1,
                'assigned_by' => $r['assigned_by'] ?: null,
                'note' => $r['note'] ?: null,
                'updated_at' => $r['updated_at'],
            ];
        }
    }

    // Compute live auto counts & active holder counts per badge
    $holderEmails = [];
    foreach ($badges as $bId => &$b) {
        $autoEmails = [];
        if ($b['badge_type'] === 'auto_rank' && $b['rank_limit'] !== null && gt_badge_is_auto_live_for_year($b['rank_year'])) {
            foreach ($ranking as $em => $info) {
                if ($info['rank'] <= $b['rank_limit']) {
                    $autoEmails[$em] = true;
                }
            }
        }
        // Include persisted auto rows
        if (!empty($ubByBadgeAndEmail[$bId])) {
            foreach ($ubByBadgeAndEmail[$bId] as $em => $row) {
                if ($row['source'] === 'auto') {
                    $autoEmails[$em] = true;
                }
            }
        }
        $b['auto_count'] = count($autoEmails);

        $active = 0;
        $allForBadge = $autoEmails;
        if (!empty($ubByBadgeAndEmail[$bId])) {
            foreach ($ubByBadgeAndEmail[$bId] as $em => $row) {
                if ($row['source'] === 'manual') $allForBadge[$em] = true;
            }
        }
        foreach (array_keys($allForBadge) as $em) {
            $ub = $ubByBadgeAndEmail[$bId][$em] ?? null;
            if ($ub && (int)$ub['is_revoked'] === 1) continue;
            $active++;
            $holderEmails[$em] = true;
        }
        $b['active_count'] = $active;
    }
    unset($b);

    // Build Top 50 2026 Leaderboard snapshot with status for the primary Top 50 badge (or first auto_rank badge)
    $primaryAutoBadgeId = null;
    foreach ($badges as $bId => $b) {
        if ($b['slug'] === 'top_50_2026') {
            $primaryAutoBadgeId = $bId;
            break;
        }
    }
    if ($primaryAutoBadgeId === null) {
        foreach ($badges as $bId => $b) {
            if ($b['badge_type'] === 'auto_rank') {
                $primaryAutoBadgeId = $bId;
                break;
            }
        }
    }

    $top50List = [];
    $top50ActiveCount = 0;
    $top50RevokedCount = 0;
    $top50HiddenCount = 0;
    $limitShow = ($primaryAutoBadgeId !== null && !empty($badges[$primaryAutoBadgeId]['rank_limit']))
        ? min(100, (int)$badges[$primaryAutoBadgeId]['rank_limit'])
        : 50;

    foreach ($ranking as $em => $info) {
        if ($info['rank'] > $limitShow) continue;
        $ub = ($primaryAutoBadgeId !== null && isset($ubByBadgeAndEmail[$primaryAutoBadgeId][$em]))
            ? $ubByBadgeAndEmail[$primaryAutoBadgeId][$em]
            : null;
        $status = 'active';
        if ($ub && (int)$ub['is_revoked'] === 1) {
            $status = 'revoked';
            $top50RevokedCount++;
        } elseif ($ub && (int)$ub['is_hidden_by_user'] === 1) {
            $status = 'hidden';
            $top50HiddenCount++;
        } else {
            $top50ActiveCount++;
        }
        $top50List[] = [
            'rank' => $info['rank'],
            'email' => $info['email'],
            'display_name' => $info['display_name'],
            'photo_url' => $info['photo_url'],
            'total_plays' => $info['total_plays'],
            'status' => $status,
            'source' => $ub['source'] ?? 'auto',
            'is_equipped' => $ub ? ((int)$ub['is_equipped'] === 1 && (int)$ub['is_hidden_by_user'] === 0 && (int)$ub['is_revoked'] === 0) : true,
        ];
    }

    $stats = [
        'total_badges' => count($badges),
        'active_badges' => count(array_filter($badges, function($b) { return !empty($b['is_active']); })),
        'total_holders' => count($holderEmails),
        'top_50_count' => $top50ActiveCount,
        'top_50_hidden' => $top50HiddenCount,
        'top_50_revoked' => $top50RevokedCount,
        'manual_grants' => array_sum(array_column($badges, 'manual_count')),
        'revoked_total' => array_sum(array_column($badges, 'revoked_count')),
        'primary_auto_badge_id' => $primaryAutoBadgeId,
    ];

    badge_respond(200, [
        'status' => 'success',
        'stats' => $stats,
        'badges' => array_values($badges),
        'top50' => $top50List,
        'assignments' => $assignments,
    ]);
}

// ── ADMIN: search users to assign/remove badges ──────────────
if ($action === 'admin_search_users' && ($_SERVER['REQUEST_METHOD'] === 'GET' || $_SERVER['REQUEST_METHOD'] === 'POST')) {
    badge_require_admin($conn, $data);
    $q = trim((string)($_GET['q'] ?? ($data['q'] ?? '')));
    $esc = $conn->real_escape_string($q);

    if ($q === '') {
        $sql = "SELECT email, display_name, photo_url, COALESCE(total_plays, 0) AS total_plays
                FROM user_profiles
                WHERE COALESCE(is_closed, 0) = 0
                ORDER BY total_plays DESC, updated_at DESC
                LIMIT 25";
    } else {
        $sql = "SELECT email, display_name, photo_url, COALESCE(total_plays, 0) AS total_plays
                FROM user_profiles
                WHERE (LOWER(email) LIKE LOWER('%$esc%') OR LOWER(COALESCE(display_name, '')) LIKE LOWER('%$esc%'))
                  AND COALESCE(is_closed, 0) = 0
                ORDER BY total_plays DESC, email ASC
                LIMIT 30";
    }

    $res = @$conn->query($sql);
    $users = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $em = strtolower(trim((string)($row['email'] ?? '')));
            if ($em === '') continue;
            $resolved = gt_badge_resolve_for_email($conn, $em);
            $users[] = [
                'email' => $em,
                'display_name' => $row['display_name'] ?: explode('@', $em)[0],
                'photo_url' => $row['photo_url'] ?: null,
                'total_plays' => (int)($row['total_plays'] ?? 0),
                'global_rank' => $resolved['global_rank'],
                'active_badge' => $resolved['active_badge'],
                'badges' => $resolved['badges'],
            ];
        }
    }
    badge_respond(200, ['status' => 'success', 'users' => $users]);
}

// ── ADMIN: create new badge ──────────────────────────────────
if ($action === 'admin_create_badge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    badge_require_admin($conn, $data);

    $name = badge_clean_str($data['name'] ?? '', 80);
    $shortLabel = badge_clean_str($data['short_label'] ?? '', 28);
    $description = badge_clean_str($data['description'] ?? '', 255);
    $iconStyle = gt_badge_resolve_icon_ref($data['icon'] ?? '', $data['animation'] ?? null, $data['color2'] ?? null, $data['icon_color'] ?? null, $data['text_color'] ?? null);
    $icon = $iconStyle['icon'];
    $animation = $iconStyle['animation'];
    $color2 = $iconStyle['color2'];
    $iconColor = $iconStyle['icon_color'];
    $textColor = $iconStyle['text_color'];
    $color = gt_badge_sanitize_color((string)($data['color'] ?? '#F50919'), '#F50919');
    $badgeType = ($data['badge_type'] ?? 'manual') === 'auto_rank' ? 'auto_rank' : 'manual';
    $rankYear = ($badgeType === 'auto_rank' && !empty($data['rank_year'])) ? max(2020, min(2100, (int)$data['rank_year'])) : null;
    $rankLimit = ($badgeType === 'auto_rank' && !empty($data['rank_limit'])) ? max(1, min(500, (int)$data['rank_limit'])) : null;
    $isActive = isset($data['is_active']) ? ((bool)$data['is_active'] ? 1 : 0) : 1;
    $sortOrder = (int)($data['sort_order'] ?? 10);

    if ($name === '') badge_respond(400, ['status' => 'error', 'message' => 'Badge name is required.']);
    if ($shortLabel === '') $shortLabel = strtoupper(badge_clean_str($name, 16));
    if (gt_badge_is_forbidden_pink_purple($color)) {
        badge_respond(400, ['status' => 'error', 'message' => 'Pink and purple colors are not allowed by GanaTube design rules.']);
    }
    if ($color2 !== null && gt_badge_is_forbidden_pink_purple($color2)) {
        badge_respond(400, ['status' => 'error', 'message' => 'Pink and purple colors are not allowed by GanaTube design rules.']);
    }
    if (($iconColor !== null && gt_badge_is_forbidden_pink_purple($iconColor)) || ($textColor !== null && gt_badge_is_forbidden_pink_purple($textColor))) {
        badge_respond(400, ['status' => 'error', 'message' => 'Pink and purple colors are not allowed by GanaTube design rules.']);
    }
    if ($badgeType === 'auto_rank' && !$rankLimit) {
        badge_respond(400, ['status' => 'error', 'message' => 'Please enter a valid Rank Limit (1–500) for auto-rank badges.']);
    }

    $slug = badge_slugify((string)($data['slug'] ?? '') ?: $name);
    // Ensure unique slug
    $baseSlug = $slug;
    $try = 1;
    while (true) {
        $chk = $conn->prepare("SELECT id FROM gt_badges WHERE slug = ? LIMIT 1");
        $chk->bind_param("s", $slug);
        $chk->execute();
        $exists = $chk->get_result()->num_rows > 0;
        $chk->close();
        if (!$exists) break;
        $try++;
        $slug = substr($baseSlug, 0, 54) . '_' . $try;
    }

    $bgColor = gt_badge_hex_to_soft_rgba($color, 0.14);
    $stmt = $conn->prepare("INSERT INTO gt_badges
        (slug, name, short_label, description, icon, animation, color2, icon_color, text_color, color, bg_color, badge_type, rank_year, rank_limit, is_active, sort_order)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    if (!$stmt) {
        badge_respond(500, ['status' => 'error', 'message' => 'Database error preparing badge insert.']);
    }
    $stmt->bind_param("ssssssssssssiiii", $slug, $name, $shortLabel, $description, $icon, $animation, $color2, $iconColor, $textColor, $color, $bgColor, $badgeType, $rankYear, $rankLimit, $isActive, $sortOrder);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        badge_respond(500, ['status' => 'error', 'message' => 'Could not create badge: ' . $err]);
    }
    $newId = (int)$conn->insert_id;
    $stmt->close();
    gt_badge_invalidate_cache();

    badge_respond(200, ['status' => 'success', 'message' => 'Badge created successfully!', 'id' => $newId, 'slug' => $slug]);
}

// ── ADMIN: update existing badge ─────────────────────────────
if ($action === 'admin_update_badge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    badge_require_admin($conn, $data);

    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) badge_respond(400, ['status' => 'error', 'message' => 'Valid badge ID required.']);

    $chk = $conn->prepare("SELECT * FROM gt_badges WHERE id = ? LIMIT 1");
    $chk->bind_param("i", $id);
    $chk->execute();
    $existing = $chk->get_result()->fetch_assoc();
    $chk->close();
    if (!$existing) badge_respond(404, ['status' => 'error', 'message' => 'Badge not found.']);

    $name = isset($data['name']) ? badge_clean_str($data['name'], 80) : (string)$existing['name'];
    $shortLabel = isset($data['short_label']) ? badge_clean_str($data['short_label'], 28) : (string)$existing['short_label'];
    $description = isset($data['description']) ? badge_clean_str($data['description'], 255) : (string)($existing['description'] ?? '');
    $existingStyle = gt_badge_row_style($existing);
    if (isset($data['icon']) || isset($data['animation']) || isset($data['color2']) || isset($data['icon_color']) || isset($data['text_color'])) {
        $iconStyle = gt_badge_resolve_icon_ref(
            $data['icon'] ?? $existing['icon'],
            array_key_exists('animation', $data) ? $data['animation'] : null,
            array_key_exists('color2', $data) ? $data['color2'] : null,
            array_key_exists('icon_color', $data) ? $data['icon_color'] : null,
            array_key_exists('text_color', $data) ? $data['text_color'] : null
        );
        $icon = $iconStyle['icon'];
        $animation = $iconStyle['animation'];
        $color2 = $iconStyle['color2'];
        $iconColor = $iconStyle['icon_color'];
        $textColor = $iconStyle['text_color'];
    } else {
        $icon = $existingStyle['icon'];
        $animation = $existingStyle['animation'];
        $color2 = $existingStyle['color2'];
        $iconColor = $existingStyle['icon_color'];
        $textColor = $existingStyle['text_color'];
    }
    $color = isset($data['color']) ? gt_badge_sanitize_color((string)$data['color'], (string)$existing['color']) : (string)$existing['color'];
    $badgeType = isset($data['badge_type']) ? ($data['badge_type'] === 'auto_rank' ? 'auto_rank' : 'manual') : (string)$existing['badge_type'];
    $rankYear = ($badgeType === 'auto_rank')
        ? (array_key_exists('rank_year', $data) ? (!empty($data['rank_year']) ? max(2020, min(2100, (int)$data['rank_year'])) : null) : ($existing['rank_year'] !== null ? (int)$existing['rank_year'] : null))
        : null;
    $rankLimit = ($badgeType === 'auto_rank')
        ? (array_key_exists('rank_limit', $data) ? (!empty($data['rank_limit']) ? max(1, min(500, (int)$data['rank_limit'])) : null) : ($existing['rank_limit'] !== null ? (int)$existing['rank_limit'] : null))
        : null;
    $isActive = array_key_exists('is_active', $data) ? ((bool)$data['is_active'] ? 1 : 0) : (int)$existing['is_active'];
    $sortOrder = array_key_exists('sort_order', $data) ? (int)$data['sort_order'] : (int)$existing['sort_order'];

    if ($name === '') badge_respond(400, ['status' => 'error', 'message' => 'Badge name cannot be empty.']);
    if ($shortLabel === '') $shortLabel = strtoupper(badge_clean_str($name, 16));
    if (gt_badge_is_forbidden_pink_purple($color)) {
        badge_respond(400, ['status' => 'error', 'message' => 'Pink and purple colors are not allowed by GanaTube design rules.']);
    }
    if ($color2 !== null && gt_badge_is_forbidden_pink_purple($color2)) {
        badge_respond(400, ['status' => 'error', 'message' => 'Pink and purple colors are not allowed by GanaTube design rules.']);
    }
    if (($iconColor !== null && gt_badge_is_forbidden_pink_purple($iconColor)) || ($textColor !== null && gt_badge_is_forbidden_pink_purple($textColor))) {
        badge_respond(400, ['status' => 'error', 'message' => 'Pink and purple colors are not allowed by GanaTube design rules.']);
    }
    if ($badgeType === 'auto_rank' && !$rankLimit) {
        badge_respond(400, ['status' => 'error', 'message' => 'Rank limit (1–500) is required for auto-rank badges.']);
    }

    $bgColor = gt_badge_hex_to_soft_rgba($color, 0.14);
    $stmt = $conn->prepare("UPDATE gt_badges
        SET name = ?, short_label = ?, description = ?, icon = ?, animation = ?, color2 = ?, icon_color = ?, text_color = ?, color = ?, bg_color = ?,
            badge_type = ?, rank_year = ?, rank_limit = ?, is_active = ?, sort_order = ?
        WHERE id = ?");
    $stmt->bind_param("sssssssssssiiiii", $name, $shortLabel, $description, $icon, $animation, $color2, $iconColor, $textColor, $color, $bgColor, $badgeType, $rankYear, $rankLimit, $isActive, $sortOrder, $id);
    $stmt->execute();
    $stmt->close();
    gt_badge_invalidate_cache();

    badge_respond(200, ['status' => 'success', 'message' => 'Badge updated successfully!']);
}

// ── ADMIN: delete badge ──────────────────────────────────────
if ($action === 'admin_delete_badge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    badge_require_admin($conn, $data);
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) badge_respond(400, ['status' => 'error', 'message' => 'Valid badge ID required.']);

    $d1 = $conn->prepare("DELETE FROM gt_user_badges WHERE badge_id = ?");
    $d1->bind_param("i", $id);
    $d1->execute();
    $d1->close();

    $d2 = $conn->prepare("DELETE FROM gt_badges WHERE id = ?");
    $d2->bind_param("i", $id);
    $d2->execute();
    $affected = $d2->affected_rows;
    $d2->close();
    gt_badge_invalidate_cache();

    if ($affected <= 0) badge_respond(404, ['status' => 'error', 'message' => 'Badge not found.']);
    badge_respond(200, ['status' => 'success', 'message' => 'Badge deleted.']);
}

// ── ADMIN: assign/restore badge to a user ────────────────────
if ($action === 'admin_assign_badge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    badge_require_admin($conn, $data);
    $emailLower = strtolower(trim((string)($data['user_email'] ?? '')));
    $badgeId = (int)($data['badge_id'] ?? 0);
    $note = badge_clean_str($data['note'] ?? '', 255);
    $equipNow = array_key_exists('equip_now', $data) ? (bool)$data['equip_now'] : true;

    if (!filter_var($emailLower, FILTER_VALIDATE_EMAIL)) {
        badge_respond(400, ['status' => 'error', 'message' => 'Please enter a valid user email address.']);
    }
    if ($badgeId <= 0) {
        badge_respond(400, ['status' => 'error', 'message' => 'Please select a badge.']);
    }

    $bChk = $conn->prepare("SELECT id, name, badge_type, rank_year, rank_limit FROM gt_badges WHERE id = ? LIMIT 1");
    $bChk->bind_param("i", $badgeId);
    $bChk->execute();
    $badgeRow = $bChk->get_result()->fetch_assoc();
    $bChk->close();
    if (!$badgeRow) badge_respond(404, ['status' => 'error', 'message' => 'Badge not found.']);

    // Check if user actually qualifies automatically (if so, keep source='auto' when restoring!)
    $source = 'manual';
    if ($badgeRow['badge_type'] === 'auto_rank' && $badgeRow['rank_limit'] !== null && gt_badge_is_auto_live_for_year($badgeRow['rank_year'] !== null ? (int)$badgeRow['rank_year'] : null)) {
        $ri = gt_badge_compute_user_rank($conn, $emailLower);
        if ($ri && $ri['rank'] !== null && $ri['rank'] <= (int)$badgeRow['rank_limit']) {
            $source = 'auto';
        }
    }

    if ($equipNow) {
        $uOther = $conn->prepare("UPDATE gt_user_badges SET is_equipped = 0 WHERE LOWER(user_email) = ? AND badge_id != ?");
        if ($uOther) {
            $uOther->bind_param("si", $emailLower, $badgeId);
            $uOther->execute();
            $uOther->close();
        }
    }

    $noteVal = $note !== '' ? $note : null;
    $isEq = $equipNow ? 1 : 0;
    $stmt = $conn->prepare("INSERT INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by, note)
                            VALUES (?, ?, ?, 0, 0, ?, 'admin', ?)
                            ON DUPLICATE KEY UPDATE
                              source = VALUES(source),
                              is_revoked = 0,
                              is_hidden_by_user = 0,
                              is_equipped = VALUES(is_equipped),
                              assigned_by = 'admin',
                              note = COALESCE(VALUES(note), note)");
    $stmt->bind_param("sisis", $emailLower, $badgeId, $source, $isEq, $noteVal);
    $stmt->execute();
    $stmt->close();
    gt_badge_invalidate_cache();

    badge_respond(200, ['status' => 'success', 'message' => 'Badge assigned to ' . $emailLower . '!']);
}

// ── ADMIN: remove/revoke badge from a user ───────────────────
if ($action === 'admin_remove_badge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    badge_require_admin($conn, $data);
    $emailLower = strtolower(trim((string)($data['user_email'] ?? '')));
    $badgeId = (int)($data['badge_id'] ?? 0);
    $note = badge_clean_str($data['note'] ?? '', 255);

    if (!filter_var($emailLower, FILTER_VALIDATE_EMAIL) || $badgeId <= 0) {
        badge_respond(400, ['status' => 'error', 'message' => 'Valid user email and badge ID required.']);
    }

    $bChk = $conn->prepare("SELECT id, badge_type, rank_year, rank_limit FROM gt_badges WHERE id = ? LIMIT 1");
    $bChk->bind_param("i", $badgeId);
    $bChk->execute();
    $badgeRow = $bChk->get_result()->fetch_assoc();
    $bChk->close();
    if (!$badgeRow) badge_respond(404, ['status' => 'error', 'message' => 'Badge not found.']);

    // Check if user is an auto-qualified holder or has a persisted auto row
    $isAutoHolder = false;
    if ($badgeRow['badge_type'] === 'auto_rank' && $badgeRow['rank_limit'] !== null) {
        $ri = gt_badge_compute_user_rank($conn, $emailLower);
        if ($ri && $ri['rank'] !== null && $ri['rank'] <= (int)$badgeRow['rank_limit']) {
            $isAutoHolder = true;
        }
    }
    $existingStmt = $conn->prepare("SELECT source FROM gt_user_badges WHERE LOWER(user_email) = ? AND badge_id = ? LIMIT 1");
    $existingStmt->bind_param("si", $emailLower, $badgeId);
    $existingStmt->execute();
    $exRow = $existingStmt->get_result()->fetch_assoc();
    $existingStmt->close();
    if ($exRow && $exRow['source'] === 'auto') {
        $isAutoHolder = true;
    }

    if ($isAutoHolder) {
        // Persist revoke so auto-ranking won't re-grant it!
        $noteVal = $note !== '' ? $note : 'Removed by admin';
        $stmt = $conn->prepare("INSERT INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by, note)
                                VALUES (?, ?, 'auto', 1, 0, 0, 'admin', ?)
                                ON DUPLICATE KEY UPDATE is_revoked = 1, is_equipped = 0, assigned_by = 'admin', note = VALUES(note)");
        $stmt->bind_param("sis", $emailLower, $badgeId, $noteVal);
        $stmt->execute();
        $stmt->close();
    } else {
        $del = $conn->prepare("DELETE FROM gt_user_badges WHERE LOWER(user_email) = ? AND badge_id = ?");
        $del->bind_param("si", $emailLower, $badgeId);
        $del->execute();
        $del->close();
    }

    gt_badge_invalidate_cache();
    badge_respond(200, ['status' => 'success', 'message' => 'Badge removed from ' . $emailLower . '.']);
}

// ── ADMIN: snapshot/sync current Top N into gt_user_badges ───
if ($action === 'admin_sync_auto' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    badge_require_admin($conn, $data);
    $badgeId = (int)($data['badge_id'] ?? 0);
    if ($badgeId <= 0) badge_respond(400, ['status' => 'error', 'message' => 'Valid badge ID required.']);

    $bChk = $conn->prepare("SELECT * FROM gt_badges WHERE id = ? AND badge_type = 'auto_rank' LIMIT 1");
    $bChk->bind_param("i", $badgeId);
    $bChk->execute();
    $badgeRow = $bChk->get_result()->fetch_assoc();
    $bChk->close();
    if (!$badgeRow) badge_respond(404, ['status' => 'error', 'message' => 'Auto-rank badge not found.']);

    $limit = max(1, min(500, (int)($badgeRow['rank_limit'] ?: 50)));
    $ranking = gt_badge_get_global_ranking($conn, $limit);
    $synced = 0;

    foreach ($ranking as $em => $info) {
        // INSERT IGNORE preserves any admin revokes or user-hidden choices!
        $stmt = $conn->prepare("INSERT IGNORE INTO gt_user_badges (user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped, assigned_by, note)
                                VALUES (?, ?, 'auto', 0, 0, 1, 'system', ?)");
        if ($stmt) {
            $noteTxt = 'Synced rank #' . $info['rank'];
            $stmt->bind_param("sis", $em, $badgeId, $noteTxt);
            $stmt->execute();
            if ($stmt->affected_rows > 0) $synced++;
            $stmt->close();
        }
    }

    gt_badge_invalidate_cache();
    badge_respond(200, [
        'status' => 'success',
        'total_ranked' => count($ranking),
        'newly_synced' => $synced,
        'message' => 'Synced top ' . count($ranking) . ' listeners (' . $synced . ' newly saved).',
    ]);
}

badge_respond(404, ['status' => 'error', 'message' => 'Invalid badge action.']);
?>
