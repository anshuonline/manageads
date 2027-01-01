<?php
// ============================================================
// GanaTube Badge System — Shared Database, Ranking & Cache Helpers
// Used by badge-api.php and chat-api.php (never emits HTTP output directly).
// Tables: gt_badges, gt_user_badges (auto-created + auto-seeded)
// Default badge: top_50_2026 (Top 50 Global 2026, auto_rank, limit 50)
// ============================================================

if (!defined('GT_BADGE_HELPERS_LOADED')) {
    define('GT_BADGE_HELPERS_LOADED', true);

    function gt_badge_allowed_icons(): array {
        return [
            'trophy', 'crown', 'award', 'medal', 'gem', 'diamond', 
            'target', 'ribbon', 'verified', 'shield', 'shield-check', 'music', 
            'music-2', 'music-4', 'guitar', 'piano', 'drum', 'mic', 
            'headphones', 'vinyl', 'waveform', 'radio', 'speaker', 'volume', 
            'play', 'playlist', 'boombox', 'podcast', 'cassette', 'turntable', 
            'metronome', 'flame', 'zap', 'sparkles', 'star', 'sparkle', 
            'heart', 'thumbs-up', 'smile', 'laugh', 'ghost', 'rocket', 
            'bug', 'gift', 'bell', 'party', 'balloon', 'cake', 
            'pizza', 'coffee', 'ice-cream', 'candy', 'cherry', 'grape', 
            'popcorn', 'beer', 'wine', 'cat', 'dog', 'bird', 
            'fish', 'rabbit', 'panda', 'squirrel', 'snail', 'paw', 
            'turtle', 'egg', 'sun', 'moon', 'moon-star', 'cloud-rain', 
            'snowflake', 'rainbow', 'leaf', 'flower', 'pine', 'mountain', 
            'waves', 'droplet', 'tornado', 'clover', 'sprout', 'wind', 
            'umbrella', 'gamepad', 'joystick', 'dice', 'spade', 'club', 
            'coins', 'bot', 'cpu', 'wand', 'compass', 'anchor', 
            'flag', 'globe', 'map-pin', 'telescope', 'lightbulb', 'camera', 
            'smartphone', 'tv', 'monitor', 'plane', 'car', 'bike', 
            'train', 'ship', 'ferris', 'coaster', 'key', 'lock', 
            'eye', 'timer', 'hourglass', 'ticket', 'castle', 'binoculars', 
            'origami', 'users', 'user-star', 'grad-cap', 'briefcase', 'landmark', 
            'pulse-heart', 'bug-hunter', 'star-half', 'code', 'trending', 'activity', 
            'gauge', 'drama', 
        ];
    }

    function gt_badge_allowed_animations(): array {
        return [
            'none', 'shine', 'shimmer', 'gradient', 'aurora', 'glow', 
            'pulse', 'float', 'wiggle', 'swing', 'breathe', 'spin', 
            'heartbeat', 'bounce', 'twinkle', 'flip', 'gradtext', 'neon', 
            'dashed', 'rainbow', 'comet', 'laser', 'dots', 'hue', 
            'ripple', 
        ];
    }

    function gt_badge_sanitize_animation($raw, string $fallback = 'none'): string {
        $v = strtolower(trim((string)($raw ?? '')));
        return in_array($v, gt_badge_allowed_animations(), true) ? $v : $fallback;
    }

    /**
     * Resolves icon + animation + secondary color + separate icon/text colors
     * from either explicit fields or the frontend's packed transport format:
     * "guitar--gradient--06b6d4--ff8800--ffee00"
     * (segments: icon, animation?, color2?, icon_color?, text_color?).
     * Returns ['icon', 'animation', 'color2', 'icon_color', 'text_color'] with
     * colors as ?string '#RRGGBB' (null = auto/accent).
     * Precedence: first valid non-'none' animation wins (explicit, then packed);
     * explicit valid hex wins over packed hex per field.
     */
    function gt_badge_resolve_icon_ref($rawIcon, $rawAnimation = null, $rawColor2 = null, $rawIconColor = null, $rawTextColor = null): array {
        $parts = explode('--', trim((string)($rawIcon ?? '')));
        $baseIcon = strtolower(trim($parts[0] ?? ''));
        if (!in_array($baseIcon, gt_badge_allowed_icons(), true)) {
            $baseIcon = 'trophy';
        }

        $packedAnim = isset($parts[1]) ? gt_badge_sanitize_animation($parts[1], '') : '';
        $packedHex = function ($idx) use ($parts) {
            if (!isset($parts[$idx]) || trim($parts[$idx]) === '') return null;
            $hex = gt_badge_sanitize_color('#' . ltrim(trim($parts[$idx]), '#'), '');
            return $hex !== '' ? $hex : null;
        };
        $packedColor2 = $packedHex(2);
        $packedIconColor = $packedHex(3);
        $packedTextColor = $packedHex(4);

        $explicitAnim = ($rawAnimation !== null && trim((string)$rawAnimation) !== '')
            ? gt_badge_sanitize_animation($rawAnimation, '')
            : '';
        if ($explicitAnim !== '' && $explicitAnim !== 'none') {
            $animation = $explicitAnim;
        } elseif ($packedAnim !== '' && $packedAnim !== 'none') {
            $animation = $packedAnim;
        } else {
            $animation = 'none';
        }

        $pickHex = function ($raw, $packed) {
            if ($raw !== null && trim((string)$raw) !== '') {
                $hex = gt_badge_sanitize_color((string)$raw, '');
                if ($hex !== '') return $hex;
            }
            return $packed;
        };

        return [
            'icon' => $baseIcon,
            'animation' => $animation,
            'color2' => $pickHex($rawColor2, $packedColor2),
            'icon_color' => $pickHex($rawIconColor, $packedIconColor),
            'text_color' => $pickHex($rawTextColor, $packedTextColor),
        ];
    }

    /** Normalized style for a gt_badges DB row (explicit columns win over packed icon). */
    function gt_badge_row_style(array $row): array {
        return gt_badge_resolve_icon_ref(
            $row['icon'] ?? 'trophy',
            $row['animation'] ?? null,
            $row['color2'] ?? null,
            $row['icon_color'] ?? null,
            $row['text_color'] ?? null
        );
    }

    function gt_badge_hex_to_soft_rgba(string $hex, float $alpha = 0.14): string {
        $clean = ltrim(trim($hex), '#');
        if (strlen($clean) === 3) {
            $clean = $clean[0].$clean[0].$clean[1].$clean[1].$clean[2].$clean[2];
        }
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $clean)) {
            return 'rgba(245, 9, 25, 0.14)';
        }
        $r = hexdec(substr($clean, 0, 2));
        $g = hexdec(substr($clean, 2, 2));
        $b = hexdec(substr($clean, 4, 2));
        return "rgba($r, $g, $b, $alpha)";
    }

    function gt_badge_sanitize_color(string $raw, string $fallback = '#F50919'): string {
        $val = trim($raw);
        if (!preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $val, $m)) {
            return $fallback;
        }
        $h = strtoupper($m[1]);
        if (strlen($h) === 3) {
            $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
        }
        return '#' . $h;
    }

    function gt_badge_sanitize_bg(string $raw, string $accentColor): string {
        $val = trim($raw);
        if ($val === '') {
            return gt_badge_hex_to_soft_rgba($accentColor, 0.14);
        }
        $hex = gt_badge_sanitize_color($val, '');
        if ($hex !== '') {
            return $hex;
        }
        if (preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/i', $val)) {
            return $val;
        }
        return gt_badge_hex_to_soft_rgba($accentColor, 0.14);
    }

    /**
     * Pink/purple restriction removed per admin request.
     */
    function gt_badge_is_forbidden_pink_purple(string $hex): bool {
        return false;
    }

    function gt_badge_cache_path(): string {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_badges_active_map_v1_' . md5(__DIR__) . '.json';
    }

    function gt_badge_invalidate_cache(): void {
        $p = gt_badge_cache_path();
        if (is_file($p)) {
            @unlink($p);
        }
    }

    function gt_badge_ensure_schema(mysqli $conn): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;

        $marker = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_badges_schema_v1_' . md5(__DIR__);
        $hasMarker = is_file($marker);

        if (!$hasMarker) {
            $ok1 = @$conn->query("CREATE TABLE IF NOT EXISTS gt_badges (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(64) NOT NULL,
                name VARCHAR(80) NOT NULL,
                short_label VARCHAR(28) NOT NULL,
                description VARCHAR(255) NOT NULL DEFAULT '',
                icon VARCHAR(64) NOT NULL DEFAULT 'trophy',
                animation VARCHAR(32) NOT NULL DEFAULT 'none',
                color2 VARCHAR(16) NULL DEFAULT NULL,
                icon_color VARCHAR(16) NULL DEFAULT NULL,
                text_color VARCHAR(16) NULL DEFAULT NULL,
                color VARCHAR(24) NOT NULL DEFAULT '#F50919',
                bg_color VARCHAR(40) NOT NULL DEFAULT 'rgba(245, 9, 25, 0.14)',
                badge_type ENUM('auto_rank', 'manual') NOT NULL DEFAULT 'manual',
                rank_year INT UNSIGNED NULL DEFAULT NULL,
                rank_limit INT UNSIGNED NULL DEFAULT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY idx_badge_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $ok2 = @$conn->query("CREATE TABLE IF NOT EXISTS gt_user_badges (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_email VARCHAR(255) NOT NULL,
                badge_id INT UNSIGNED NOT NULL,
                source ENUM('auto', 'manual') NOT NULL DEFAULT 'manual',
                is_revoked TINYINT(1) NOT NULL DEFAULT 0,
                is_hidden_by_user TINYINT(1) NOT NULL DEFAULT 0,
                is_equipped TINYINT(1) NOT NULL DEFAULT 1,
                assigned_by VARCHAR(64) NULL DEFAULT NULL,
                note VARCHAR(255) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY idx_user_badge (user_email, badge_id),
                INDEX idx_badge_id (badge_id),
                INDEX idx_user_email (user_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            if ($ok1 && $ok2) {
                // Auto-seed the 2026 Top 50 Global badge once
                $slug = 'top_50_2026';
                $chk = @$conn->query("SELECT id FROM gt_badges WHERE slug = '$slug' LIMIT 1");
                if ($chk && $chk->num_rows === 0) {
                    $name = 'Top 50 Global 2026';
                    $shortLabel = "TOP 50 '26";
                    $desc = 'Awarded to the top 50 global listeners in 2026 based on total plays ranking.';
                    $icon = 'trophy';
                    $color = '#F59E0B';
                    $bgColor = 'rgba(245, 158, 11, 0.14)';
                    $stmt = @$conn->prepare("INSERT IGNORE INTO gt_badges
                        (slug, name, short_label, description, icon, color, bg_color, badge_type, rank_year, rank_limit, is_active, sort_order)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'auto_rank', 2026, 50, 1, 1)");
                    if ($stmt) {
                        $stmt->bind_param("sssssss", $slug, $name, $shortLabel, $desc, $icon, $color, $bgColor);
                        $stmt->execute();
                        $stmt->close();
                    }
                }
                @file_put_contents($marker, (string)time());
            }
        }

        // Column migrations for existing installs (run once per request, cheap SHOW COLUMNS).
        static $colsChecked = false;
        if (!$colsChecked) {
            $colsChecked = true;
            $colInfo = [];
            $cRes = @$conn->query("SHOW COLUMNS FROM gt_badges");
            if ($cRes) {
                while ($c = $cRes->fetch_assoc()) {
                    $colInfo[strtolower((string)$c['Field'])] = $c;
                }
            }
            if (!empty($colInfo)) {
                if (!isset($colInfo['animation'])) {
                    @$conn->query("ALTER TABLE gt_badges ADD COLUMN animation VARCHAR(32) NOT NULL DEFAULT 'none'");
                }
                if (!isset($colInfo['color2'])) {
                    @$conn->query("ALTER TABLE gt_badges ADD COLUMN color2 VARCHAR(16) NULL DEFAULT NULL");
                }
                if (!isset($colInfo['icon_color'])) {
                    @$conn->query("ALTER TABLE gt_badges ADD COLUMN icon_color VARCHAR(16) NULL DEFAULT NULL");
                }
                if (!isset($colInfo['text_color'])) {
                    @$conn->query("ALTER TABLE gt_badges ADD COLUMN text_color VARCHAR(16) NULL DEFAULT NULL");
                }
                if (!isset($colInfo['season'])) {
                    @$conn->query("ALTER TABLE gt_badges ADD COLUMN season VARCHAR(40) NULL DEFAULT NULL");
                }
                if (!isset($colInfo['category'])) {
                    @$conn->query("ALTER TABLE gt_badges ADD COLUMN category VARCHAR(40) NULL DEFAULT NULL");
                }
                $iconLen = 0;
                if (isset($colInfo['icon']['Type']) && preg_match('/\((\d+)\)/', (string)$colInfo['icon']['Type'], $im)) {
                    $iconLen = (int)$im[1];
                }
                if (isset($colInfo['icon']) && $iconLen < 64) {
                    @$conn->query("ALTER TABLE gt_badges MODIFY icon VARCHAR(64) NOT NULL DEFAULT 'trophy'");
                }
            }
        }
    }

    /**
     * Fetches global rankings from user_profiles up to $maxLimit.
     * Matches user-api.php leaderboard ordering: total_plays DESC, email ASC.
     * Returns map: lower(email) => ['rank' => int, 'email' => string, 'display_name' => string, 'photo_url' => ?string, 'total_plays' => int]
     */
    function gt_badge_get_global_ranking(mysqli $conn, int $maxLimit = 50): array {
        $limit = max(1, min(500, $maxLimit));
        $sql = "SELECT email, display_name, photo_url, COALESCE(total_plays, 0) AS total_plays
                FROM user_profiles
                WHERE COALESCE(total_plays, 0) > 0 AND COALESCE(is_closed, 0) = 0
                ORDER BY total_plays DESC, email ASC
                LIMIT $limit";
        $res = @$conn->query($sql);
        $map = [];
        $rank = 0;
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $emailLower = strtolower(trim((string)($row['email'] ?? '')));
                if ($emailLower === '') continue;
                $rank++;
                $rawName = trim((string)($row['display_name'] ?? ''));
                if ($rawName === '') {
                    $prefix = explode('@', $emailLower)[0];
                    $rawName = ucfirst((string)preg_replace('/[^a-zA-Z0-9 _.-]/', '', $prefix)) ?: 'Listener';
                }
                $map[$emailLower] = [
                    'rank' => $rank,
                    'email' => $emailLower,
                    'display_name' => $rawName,
                    'photo_url' => !empty($row['photo_url']) ? (string)$row['photo_url'] : null,
                    'total_plays' => max(0, (int)($row['total_plays'] ?? 0)),
                ];
            }
        }
        return $map;
    }

    function gt_badge_compute_user_rank(mysqli $conn, string $emailLower): ?array {
        $esc = $conn->real_escape_string($emailLower);
        $res = @$conn->query("SELECT COALESCE(total_plays, 0) AS total_plays, COALESCE(is_closed, 0) AS is_closed
                              FROM user_profiles WHERE LOWER(email) = '$esc' LIMIT 1");
        if (!$res || $res->num_rows === 0) return null;
        $row = $res->fetch_assoc();
        $plays = max(0, (int)($row['total_plays'] ?? 0));
        if ($plays <= 0 || (int)($row['is_closed'] ?? 0) === 1) {
            return ['rank' => null, 'total_plays' => $plays];
        }
        // Tie-breaker matches ORDER BY total_plays DESC, email ASC
        $rankRes = @$conn->query("SELECT COUNT(*) AS ahead FROM user_profiles
                                  WHERE COALESCE(is_closed, 0) = 0
                                    AND COALESCE(total_plays, 0) > 0
                                    AND (COALESCE(total_plays, 0) > $plays OR (COALESCE(total_plays, 0) = $plays AND LOWER(email) < '$esc'))");
        $ahead = ($rankRes && ($r = $rankRes->fetch_assoc())) ? (int)$r['ahead'] : 0;
        return ['rank' => $ahead + 1, 'total_plays' => $plays];
    }

    function gt_badge_public_shape(array $badgeRow, ?int $rank = null): array {
        $style = gt_badge_row_style($badgeRow);
        return [
            'id' => (int)$badgeRow['id'],
            'slug' => (string)$badgeRow['slug'],
            'name' => (string)$badgeRow['name'],
            'short_label' => (string)$badgeRow['short_label'],
            'description' => (string)($badgeRow['description'] ?? ''),
            'icon' => $style['icon'],
            'animation' => $style['animation'],
            'color2' => $style['color2'] ?? '',
            'icon_color' => $style['icon_color'] ?? '',
            'text_color' => $style['text_color'] ?? '',
            'color' => (string)($badgeRow['color'] ?? '#F50919'),
            'bg_color' => (string)($badgeRow['bg_color'] ?? 'rgba(245, 9, 25, 0.14)'),
            'season' => (string)($badgeRow['season'] ?? ''),
            'category' => (string)($badgeRow['category'] ?? ''),
            'badge_type' => (string)($badgeRow['badge_type'] ?? 'manual'),
            'rank_year' => $badgeRow['rank_year'] !== null ? (int)$badgeRow['rank_year'] : null,
            'rank_limit' => $badgeRow['rank_limit'] !== null ? (int)$badgeRow['rank_limit'] : null,
            'rank' => $rank,
        ];
    }

    function gt_badge_is_auto_live_for_year(?int $rankYear): bool {
        if ($rankYear === null || $rankYear <= 0) return true;
        $currentYear = (int)date('Y');
        // Auto-live during/before the target year. After that year ends, synced rows in gt_user_badges preserve winners!
        return $currentYear <= $rankYear;
    }

    /**
     * Resolves all earned (non-revoked) badges for a single user email.
     * Returns ['badges' => [...], 'active_badge' => ?array, 'global_rank' => ?int, 'total_plays' => int]
     */
    function gt_badge_resolve_for_email(mysqli $conn, string $emailRaw): array {
        gt_badge_ensure_schema($conn);
        $emailLower = strtolower(trim($emailRaw));
        if ($emailLower === '') {
            return ['badges' => [], 'active_badge' => null, 'global_rank' => null, 'total_plays' => 0];
        }

        $rankInfo = gt_badge_compute_user_rank($conn, $emailLower);
        $globalRank = $rankInfo['rank'] ?? null;
        $totalPlays = $rankInfo['total_plays'] ?? 0;

        $badges = [];
        $bRes = @$conn->query("SELECT * FROM gt_badges WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
        if ($bRes) {
            while ($b = $bRes->fetch_assoc()) {
                $badges[(int)$b['id']] = $b;
            }
        }
        if (empty($badges)) {
            return ['badges' => [], 'active_badge' => null, 'global_rank' => $globalRank, 'total_plays' => $totalPlays];
        }

        $ubMap = [];
        $ubStmt = @$conn->prepare("SELECT badge_id, source, is_revoked, is_hidden_by_user, is_equipped, note
                                   FROM gt_user_badges WHERE LOWER(user_email) = ?");
        if ($ubStmt) {
            $ubStmt->bind_param("s", $emailLower);
            $ubStmt->execute();
            $ubRes = $ubStmt->get_result();
            while ($r = $ubRes->fetch_assoc()) {
                $ubMap[(int)$r['badge_id']] = $r;
            }
            $ubStmt->close();
        }

        $earned = [];
        $explicitEquippedId = null;
        $fallbackEquippedId = null;

        foreach ($badges as $bId => $b) {
            $ub = $ubMap[$bId] ?? null;
            $isRevoked = $ub ? ((int)$ub['is_revoked'] === 1) : false;
            if ($isRevoked) continue;

            $isManualGrant = $ub && ($ub['source'] === 'manual');
            $isPersistedAuto = $ub && ($ub['source'] === 'auto');
            $rankLimit = $b['rank_limit'] !== null ? (int)$b['rank_limit'] : null;
            $rankYear = $b['rank_year'] !== null ? (int)$b['rank_year'] : null;
            $qualifiesLive = (
                $b['badge_type'] === 'auto_rank' &&
                $rankLimit !== null &&
                $globalRank !== null &&
                $globalRank <= $rankLimit &&
                gt_badge_is_auto_live_for_year($rankYear)
            );

            if (!$isManualGrant && !$isPersistedAuto && !$qualifiesLive) {
                continue;
            }

            $isHiddenByUser = $ub ? ((int)$ub['is_hidden_by_user'] === 1) : false;
            $hasExplicitRow = ($ub !== null);
            $rowEquipped = $ub ? ((int)$ub['is_equipped'] === 1 && !$isHiddenByUser) : false;

            $shape = gt_badge_public_shape($b, ($b['badge_type'] === 'auto_rank' && $qualifiesLive) ? $globalRank : null);
            $shape['source'] = $isManualGrant ? 'manual' : 'auto';
            $shape['is_hidden'] = $isHiddenByUser;
            $shape['is_equipped'] = false;
            $shape['note'] = $ub['note'] ?? null;

            if ($hasExplicitRow && $rowEquipped && $explicitEquippedId === null) {
                $explicitEquippedId = (int)$bId;
            } elseif (!$hasExplicitRow && !$isHiddenByUser && $fallbackEquippedId === null) {
                $fallbackEquippedId = (int)$bId;
            }
            $earned[] = $shape;
        }

        // Prefer explicitly equipped row (e.g. user pick or admin equip_now), otherwise first implicit auto badge
        $activeId = $explicitEquippedId !== null ? $explicitEquippedId : $fallbackEquippedId;
        $activeBadge = null;
        foreach ($earned as &$item) {
            if ($activeId !== null && (int)$item['id'] === $activeId && !$item['is_hidden']) {
                $item['is_equipped'] = true;
                $activeBadge = gt_badge_public_shape($badges[$activeId], $item['rank']);
            }
        }
        unset($item);

        return [
            'badges' => $earned,
            'active_badge' => $activeBadge,
            'global_rank' => $globalRank,
            'total_plays' => $totalPlays,
        ];
    }

    /**
     * Builds & caches email => activeBadge (public shape) for fast chat-api.php attachment (60s TTL).
     * Never exposed directly to clients (server-side lookup only).
     */
    function gt_badge_get_active_map(mysqli $conn): array {
        gt_badge_ensure_schema($conn);
        $cachePath = gt_badge_cache_path();
        $raw = @file_get_contents($cachePath);
        if ($raw !== false) {
            $parsed = @json_decode($raw, true);
            if (is_array($parsed) && !empty($parsed['ts']) && (time() - (int)$parsed['ts']) < 60 && is_array($parsed['map'] ?? null)) {
                return $parsed['map'];
            }
        }

        $badges = [];
        $maxRankNeeded = 0;
        $bRes = @$conn->query("SELECT * FROM gt_badges WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
        if ($bRes) {
            while ($b = $bRes->fetch_assoc()) {
                $bId = (int)$b['id'];
                $badges[$bId] = $b;
                $rYear = $b['rank_year'] !== null ? (int)$b['rank_year'] : null;
                $rLim = $b['rank_limit'] !== null ? (int)$b['rank_limit'] : 0;
                if ($b['badge_type'] === 'auto_rank' && $rLim > $maxRankNeeded && gt_badge_is_auto_live_for_year($rYear)) {
                    $maxRankNeeded = $rLim;
                }
            }
        }

        if (empty($badges)) {
            @file_put_contents($cachePath, json_encode(['ts' => time(), 'map' => []]), LOCK_EX);
            return [];
        }

        $rankings = $maxRankNeeded > 0 ? gt_badge_get_global_ranking($conn, $maxRankNeeded) : [];

        // Load all gt_user_badges rows (typically small — hundreds of rows at most)
        $ubByEmail = [];
        $ubRes = @$conn->query("SELECT user_email, badge_id, source, is_revoked, is_hidden_by_user, is_equipped
                                FROM gt_user_badges");
        if ($ubRes) {
            while ($r = $ubRes->fetch_assoc()) {
                $em = strtolower(trim((string)($r['user_email'] ?? '')));
                if ($em === '') continue;
                $ubByEmail[$em][(int)$r['badge_id']] = $r;
            }
        }

        // Collect all candidate emails (ranked top N + explicit rows)
        $allEmails = array_unique(array_merge(array_keys($rankings), array_keys($ubByEmail)));
        $activeMap = [];

        foreach ($allEmails as $em) {
            $userRank = isset($rankings[$em]) ? (int)$rankings[$em]['rank'] : null;
            $ubMap = $ubByEmail[$em] ?? [];
            $explicitChosen = null;
            $fallbackChosen = null;

            foreach ($badges as $bId => $b) {
                $ub = $ubMap[$bId] ?? null;
                if ($ub && (int)$ub['is_revoked'] === 1) continue;

                $isManualGrant = $ub && ($ub['source'] === 'manual');
                $isPersistedAuto = $ub && ($ub['source'] === 'auto');
                $rLimit = $b['rank_limit'] !== null ? (int)$b['rank_limit'] : null;
                $rYear = $b['rank_year'] !== null ? (int)$b['rank_year'] : null;
                $qualifiesLive = (
                    $b['badge_type'] === 'auto_rank' &&
                    $rLimit !== null &&
                    $userRank !== null &&
                    $userRank <= $rLimit &&
                    gt_badge_is_auto_live_for_year($rYear)
                );

                if (!$isManualGrant && !$isPersistedAuto && !$qualifiesLive) continue;

                $isHidden = $ub ? ((int)$ub['is_hidden_by_user'] === 1) : false;
                if ($isHidden) continue;

                $shape = gt_badge_public_shape($b, ($b['badge_type'] === 'auto_rank' && $qualifiesLive) ? $userRank : null);
                if ($ub !== null && (int)$ub['is_equipped'] === 1 && $explicitChosen === null) {
                    $explicitChosen = $shape;
                } elseif ($ub === null && $fallbackChosen === null) {
                    $fallbackChosen = $shape;
                }
            }

            $chosen = $explicitChosen !== null ? $explicitChosen : $fallbackChosen;
            if ($chosen !== null) {
                $activeMap[$em] = $chosen;
            }
        }

        @file_put_contents($cachePath, json_encode(['ts' => time(), 'map' => $activeMap]), LOCK_EX);
        return $activeMap;
    }

    /**
     * Returns visible (non-hidden, non-revoked) badges for a public profile view (zero email exposed).
     */
    function gt_badge_get_public_for_email(mysqli $conn, string $emailRaw): array {
        $resolved = gt_badge_resolve_for_email($conn, $emailRaw);
        $visible = [];
        foreach ($resolved['badges'] as $b) {
            if (!empty($b['is_hidden'])) continue;
            $visible[] = [
                'id' => $b['id'],
                'slug' => $b['slug'],
                'name' => $b['name'],
                'short_label' => $b['short_label'],
                'description' => $b['description'],
                'icon' => $b['icon'],
                'animation' => $b['animation'] ?? 'none',
                'color2' => $b['color2'] ?? '',
                'icon_color' => $b['icon_color'] ?? '',
                'text_color' => $b['text_color'] ?? '',
                'color' => $b['color'],
                'bg_color' => $b['bg_color'],
                'season' => $b['season'] ?? '',
                'category' => $b['category'] ?? '',
                'badge_type' => $b['badge_type'],
                'rank_year' => $b['rank_year'],
                'rank_limit' => $b['rank_limit'],
                'rank' => $b['rank'],
                'is_equipped' => $b['is_equipped'],
            ];
        }
        return [
            'active_badge' => $resolved['active_badge'],
            'badges' => $visible,
        ];
    }
}
?>
