<?php
// ============================================================
// GanaTube Status API (24-Hour Ephemeral Stories — Text & Image Only)
// Tables: gt_statuses, gt_status_views (auto-created if missing)
// Storage: __DIR__/uploads/status/ (strictly <= 20 KB images, auto-deleted after 24h)
// Security:
//   - Video & SVG uploads strictly forbidden (magic-byte MIME check via getimagesizefromstring)
//   - Links / URLs strictly forbidden in status text
//   - Server-side <= 20 KB enforcement (GD re-compress fallback or reject)
//   - Automatic 24h DB + disk cleanup (throttled every 5 min + manual ?action=cleanup)
//   - Admin actions protected by admin_settings / gtanalytic_access_keys
// ============================================================
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");
// Do NOT send no-store globally — set per-action headers so public feed & images cache on Cloudflare CDN
$noCacheActions = ['create', 'delete', 'toggle_privacy', 'view', 'viewers', 'cleanup', 'admin_overview', 'admin_set_privacy', 'admin_delete', 'admin_cleanup'];
if (in_array($_GET['action'] ?? '', $noCacheActions, true) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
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
$conn->set_charset("utf8mb4");
@$conn->query("SET time_zone = '+05:30'");

define('GT_STATUS_MAX_IMAGE_BYTES', 20480); // Strict 20 KB cap
define('GT_STATUS_MAX_RAW_BYTES', 512000);  // Reject absurd base64 payloads early
define('GT_STATUS_TTL_HOURS', 24);          // Auto-delete after 24 hours
define('GT_STATUS_MAX_CLIP_SEC', 30);       // Max 30s music/video clip duration
define('GT_STATUS_MIN_CLIP_SEC', 5);        // Min 5s music duration
define('GT_STATUS_MAX_PER_USER', 10);       // Prevent spam flooding
define('GT_STATUS_UPLOAD_DIR', __DIR__ . '/uploads/status/');

$action = $_GET['action'] ?? '';
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput ?: '', true);
if (!is_array($data)) {
    $data = [];
}

function status_respond($code, $payload) {
    http_response_code($code);
    echo json_encode($payload);
    exit();
}

function status_clean_text($str, $maxLen = 280) {
    $s = trim((string)($str ?? ''));
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    $s = str_replace("\r\n", "\n", $s);
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $maxLen, 'UTF-8');
    }
    return substr($s, 0, $maxLen);
}

function status_has_link($text) {
    $s = trim((string)($text ?? ''));
    if ($s === '') return false;
    $tlds = 'com|in|net|org|co|io|me|tv|gg|ly|bit|app|dev|xyz|info|biz|edu|gov|uk|us|pk|bd|ae|club|online|site|store|tech|live|link|click|top|icu|pro|ai|fm|to|cc|ws|gl|be|de|fr|ru|jp|cn|br|au|ca|nl|se|no|ch|it|es|pl|tr|id|ph|vn|th|my|sg|za|ng|ke|shorturl|tinyurl|youtu';
    $patterns = [
        '/(?:https?:\/\/|ftp:\/\/|www\.)\S+/i',
        '/\b[a-z0-9-]+\s*(?:\.|\s+dot\s+)\s*(?:' . $tlds . ')\b(?:\/\S*)?/i',
        '/\b(?:t\.me|wa\.me|bit\.ly|youtu\.be|goo\.gl|tinyurl\.com|is\.gd|rb\.gy|shorturl\.at)\b/i',
        '/\b(?:\d{1,3}\.){3}\d{1,3}(?::\d+)?(?:\/\S*)?\b/',
        '/\b(?:discord\.gg|instagram\.com|facebook\.com|twitter\.com|x\.com|telegram\.me)\b/i',
    ];
    foreach ($patterns as $pat) {
        if (preg_match($pat, $s) === 1) {
            return true;
        }
    }
    return false;
}

function status_ensure_upload_dir() {
    $dir = GT_STATUS_UPLOAD_DIR;
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true)) {
            return false;
        }
    }
    // Block script execution inside uploads/status/ + nosniff + 24h immutable Cloudflare CDN cache for ≤20KB photos
    $htaccess = $dir . '.htaccess';
    $marker = '# GT-STATUS-CF-CACHE-V3';
    $existing = is_file($htaccess) ? (string)@file_get_contents($htaccess) : '';
    if (strpos($existing, $marker) === false) {
        $rules = $marker . "\n"
            . "Options -Indexes -ExecCGI\n"
            . "<IfModule mod_php.c>\n"
            . "  php_flag engine off\n"
            . "</IfModule>\n"
            . "<IfModule mod_php7.c>\n"
            . "  php_flag engine off\n"
            . "</IfModule>\n"
            . "<IfModule mod_php8.c>\n"
            . "  php_flag engine off\n"
            . "</IfModule>\n"
            . "<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|php8|phar|pl|py|cgi|sh|exe|html|htm|svg|js|mjs|xml)$\">\n"
            . "  <IfModule mod_authz_core.c>\n"
            . "    Require all denied\n"
            . "  </IfModule>\n"
            . "  <IfModule !mod_authz_core.c>\n"
            . "    Order Allow,Deny\n"
            . "    Deny from all\n"
            . "  </IfModule>\n"
            . "</FilesMatch>\n"
            . "<IfModule mod_headers.c>\n"
            . "  Header always set X-Content-Type-Options \"nosniff\"\n"
            . "  <FilesMatch \"\\.(webp|jpg|jpeg|png)$\">\n"
            . "    Header set Cache-Control \"public, max-age=86400, immutable\"\n"
            . "    Header set Cloudflare-CDN-Cache-Control \"max-age=86400\"\n"
            . "    Header set CDN-Cache-Control \"max-age=86400\"\n"
            . "  </FilesMatch>\n"
            . "</IfModule>\n";
        @file_put_contents($htaccess, $rules);
    }
    return true;
}

function status_feed_cache_path() {
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_status_public_feed_' . md5(__DIR__) . '.json';
}

function status_invalidate_feed_cache() {
    $path = status_feed_cache_path();
    if (is_file($path)) {
        @unlink($path);
    }
}

function status_send_cf_public_headers($etag, $maxAge = 30, $sMaxAge = 60, $swr = 120) {
    header_remove('Pragma');
    header_remove('Expires');
    header("Cache-Control: public, max-age={$maxAge}, s-maxage={$sMaxAge}, stale-while-revalidate={$swr}");
    header("CDN-Cache-Control: max-age={$sMaxAge}, stale-while-revalidate={$swr}");
    header("Cloudflare-CDN-Cache-Control: max-age={$sMaxAge}, stale-while-revalidate={$swr}");
    header("Vary: Accept-Encoding");
    header("ETag: \"{$etag}\"");
    $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch !== '' && trim($ifNoneMatch, '"') === trim($etag, '"')) {
        http_response_code(304);
        exit();
    }
}

function status_ensure_tables(mysqli $conn) {
    static $ready = false;
    if ($ready) return;
    $sql1 = "CREATE TABLE IF NOT EXISTS gt_statuses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_uid VARCHAR(128) NOT NULL,
        user_name VARCHAR(100) NOT NULL,
        user_avatar VARCHAR(500) NULL,
        user_email VARCHAR(191) NULL,
        media_type ENUM('text', 'image', 'youtube') NOT NULL DEFAULT 'text',
        text_content VARCHAR(280) NULL,
        text_font VARCHAR(32) NOT NULL DEFAULT 'modern',
        text_color VARCHAR(16) NOT NULL DEFAULT '#FFFFFF',
        text_align ENUM('left', 'center', 'right') NOT NULL DEFAULT 'center',
        text_style ENUM('plain', 'highlight', 'outline') NOT NULL DEFAULT 'plain',
        bg_preset VARCHAR(32) NOT NULL DEFAULT 'amoled',
        image_file VARCHAR(128) NULL,
        image_bytes INT UNSIGNED NOT NULL DEFAULT 0,
        song_video_id VARCHAR(32) NULL,
        song_title VARCHAR(200) NULL,
        song_artist VARCHAR(160) NULL,
        song_thumbnail VARCHAR(500) NULL,
        song_duration INT UNSIGNED NOT NULL DEFAULT 0,
        song_start_sec INT UNSIGNED NOT NULL DEFAULT 0,
        song_clip_sec TINYINT UNSIGNED NOT NULL DEFAULT 15,
        is_private TINYINT(1) NOT NULL DEFAULT 0,
        is_official TINYINT(1) NOT NULL DEFAULT 0,
        view_count INT UNSIGNED NOT NULL DEFAULT 0,
        like_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        INDEX idx_expires (expires_at),
        INDEX idx_user (user_uid),
        INDEX idx_public_feed (is_private, expires_at, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    $sql2 = "CREATE TABLE IF NOT EXISTS gt_status_views (
        id INT AUTO_INCREMENT PRIMARY KEY,
        status_id INT NOT NULL,
        viewer_uid VARCHAR(128) NOT NULL,
        viewer_name VARCHAR(100) NULL,
        viewer_avatar VARCHAR(500) NULL,
        viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_status_viewer (status_id, viewer_uid),
        INDEX idx_status (status_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    // Permanent lightweight aggregates (survive 24h deletion so GTAnalytic keeps history)
    $sql3 = "CREATE TABLE IF NOT EXISTS gt_status_analytics_daily (
        stat_date DATE PRIMARY KEY,
        total_created INT UNSIGNED NOT NULL DEFAULT 0,
        text_created INT UNSIGNED NOT NULL DEFAULT 0,
        image_created INT UNSIGNED NOT NULL DEFAULT 0,
        music_created INT UNSIGNED NOT NULL DEFAULT 0,
        total_views INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    $sql4 = "CREATE TABLE IF NOT EXISTS gt_status_analytics_users (
        user_uid VARCHAR(128) PRIMARY KEY,
        user_name VARCHAR(100) NOT NULL DEFAULT 'User',
        user_avatar VARCHAR(500) NULL,
        user_email VARCHAR(191) NULL,
        total_created INT UNSIGNED NOT NULL DEFAULT 0,
        text_created INT UNSIGNED NOT NULL DEFAULT 0,
        image_created INT UNSIGNED NOT NULL DEFAULT 0,
        music_created INT UNSIGNED NOT NULL DEFAULT 0,
        total_views INT UNSIGNED NOT NULL DEFAULT 0,
        last_created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_total_created (total_created)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    $sql5 = "CREATE TABLE IF NOT EXISTS gt_status_likes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        status_id INT NOT NULL,
        user_uid VARCHAR(128) NOT NULL,
        user_name VARCHAR(100) NULL,
        user_avatar VARCHAR(500) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_status_like (status_id, user_uid),
        INDEX idx_status (status_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    @$conn->query($sql1);
    @$conn->query($sql2);
    @$conn->query($sql3);
    @$conn->query($sql4);
    @$conn->query($sql5);
    // Ensure newer columns exist on upgrades
    @$conn->query("ALTER TABLE gt_statuses MODIFY COLUMN media_type ENUM('text', 'image', 'youtube') NOT NULL DEFAULT 'text'");
    @$conn->query("ALTER TABLE gt_statuses ADD COLUMN is_official TINYINT(1) NOT NULL DEFAULT 0");
    @$conn->query("ALTER TABLE gt_statuses ADD COLUMN like_count INT UNSIGNED NOT NULL DEFAULT 0");
    @$conn->query("ALTER TABLE gt_status_views ADD COLUMN viewer_name VARCHAR(100) NULL");
    @$conn->query("ALTER TABLE gt_status_views ADD COLUMN viewer_avatar VARCHAR(500) NULL");
    $ready = true;
}

function status_delete_image_file($fileName) {
    if (!$fileName || !is_string($fileName)) return 0;
    $safe = basename($fileName);
    if ($safe === '' || $safe === '.' || $safe === '..' || !preg_match('/^st_[a-f0-9]{16,32}\.(webp|jpg|png)$/i', $safe)) {
        return 0;
    }
    $full = GT_STATUS_UPLOAD_DIR . $safe;
    if (is_file($full)) {
        $size = (int) @filesize($full);
        if (@unlink($full)) {
            return $size;
        }
    }
    return 0;
}

function status_cleanup_expired(mysqli $conn, $force = false) {
    status_ensure_tables($conn);
    $lockFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_status_cleanup_' . md5(__DIR__) . '.ts';
    if (!$force && is_file($lockFile) && (time() - (int)@file_get_contents($lockFile)) < 300) {
        return ["skipped" => true, "deleted_rows" => 0, "deleted_files" => 0, "freed_bytes" => 0];
    }
    @file_put_contents($lockFile, (string)time(), LOCK_EX);

    $deletedRows = 0;
    $deletedFiles = 0;
    $freedBytes = 0;
    $expiredIds = [];

    // Official statuses honor custom expires_at (can exceed 24h); user statuses strictly expire after 24h
    $res = @$conn->query("SELECT id, image_file FROM gt_statuses WHERE expires_at <= NOW() OR (is_official = 0 AND created_at <= DATE_SUB(NOW(), INTERVAL " . GT_STATUS_TTL_HOURS . " HOUR))");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $expiredIds[] = (int)$row['id'];
            if (!empty($row['image_file'])) {
                $freed = status_delete_image_file($row['image_file']);
                if ($freed > 0) {
                    $deletedFiles++;
                    $freedBytes += $freed;
                }
            }
        }
    }

    if (!empty($expiredIds)) {
        $in = implode(',', $expiredIds);
        @$conn->query("DELETE FROM gt_status_views WHERE status_id IN ($in)");
        @$conn->query("DELETE FROM gt_status_likes WHERE status_id IN ($in)");
        @$conn->query("DELETE FROM gt_statuses WHERE id IN ($in)");
        $deletedRows = max(0, (int)$conn->affected_rows);
        status_invalidate_feed_cache();
    }

    // Sweep orphaned files older than 24h in uploads/status/
    if (is_dir(GT_STATUS_UPLOAD_DIR)) {
        $activeFiles = [];
        $activeRes = @$conn->query("SELECT image_file FROM gt_statuses WHERE image_file IS NOT NULL AND image_file <> ''");
        if ($activeRes) {
            while ($r = $activeRes->fetch_assoc()) {
                $activeFiles[basename($r['image_file'])] = true;
            }
        }
        $cutoff = time() - (GT_STATUS_TTL_HOURS * 3600);
        $entries = @scandir(GT_STATUS_UPLOAD_DIR);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.htaccess') continue;
                if (!preg_match('/^st_[a-f0-9]{16,32}\.(webp|jpg|png)$/i', $entry)) continue;
                $full = GT_STATUS_UPLOAD_DIR . $entry;
                if (!is_file($full)) continue;
                $mtime = (int)@filemtime($full);
                if (!isset($activeFiles[$entry]) && $mtime < $cutoff) {
                    $sz = (int)@filesize($full);
                    if (@unlink($full)) {
                        $deletedFiles++;
                        $freedBytes += $sz;
                    }
                }
            }
        }
    }

    return [
        "skipped" => false,
        "deleted_rows" => $deletedRows,
        "deleted_files" => $deletedFiles,
        "freed_bytes" => $freedBytes,
    ];
}

function status_require_admin(mysqli $conn, array $data) {
    $pwd = trim((string)($_GET['pwd'] ?? ($data['pwd'] ?? '')));
    if ($pwd === '') status_respond(401, ["status" => "error", "message" => "Admin password required."]);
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
    status_respond(403, ["status" => "error", "message" => "Unauthorized admin credentials."]);
}

function status_image_url($fileName) {
    if (!$fileName) return null;
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $protocol = $isHttps ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'manageads.ganatube.in';
    return $protocol . $host . '/uploads/status/' . basename($fileName);
}

function status_format_row(array $row, $includePrivateMeta = false) {
    $now = time();
    $expiresTs = strtotime($row['expires_at'] ?? '') ?: ($now + 86400);
    $createdTs = strtotime($row['created_at'] ?? '') ?: $now;
    $out = [
        "id" => (int)$row['id'],
        "user_uid" => $row['user_uid'],
        "user_name" => $row['user_name'],
        "user_avatar" => $row['user_avatar'] ?: null,
        "media_type" => $row['media_type'],
        "text_content" => $row['text_content'] ?: '',
        "text_font" => $row['text_font'] ?: 'modern',
        "text_color" => $row['text_color'] ?: '#FFFFFF',
        "text_align" => $row['text_align'] ?: 'center',
        "text_style" => $row['text_style'] ?: 'plain',
        "bg_preset" => $row['bg_preset'] ?: 'amoled',
        "image_url" => !empty($row['image_file']) ? status_image_url($row['image_file']) : null,
        "image_bytes" => (int)($row['image_bytes'] ?? 0),
        "song" => !empty($row['song_video_id']) ? [
            "videoId" => $row['song_video_id'],
            "title" => $row['song_title'] ?: '',
            "artist" => $row['song_artist'] ?: '',
            "thumbnail" => $row['song_thumbnail'] ?: '',
            "duration" => (int)($row['song_duration'] ?? 0),
            "startSec" => (int)($row['song_start_sec'] ?? 0),
            "clipSec" => max(GT_STATUS_MIN_CLIP_SEC, min(GT_STATUS_MAX_CLIP_SEC, (int)($row['song_clip_sec'] ?? 15))),
        ] : null,
        "is_private" => ((int)($row['is_private'] ?? 0)) === 1,
        "is_official" => ((int)($row['is_official'] ?? 0)) === 1 || ($row['user_uid'] ?? '') === 'ganatube_official',
        "view_count" => (int)($row['view_count'] ?? 0),
        "like_count" => (int)($row['like_count'] ?? 0),
        "created_at" => date('c', $createdTs),
        "expires_at" => date('c', $expiresTs),
        "remaining_seconds" => max(0, $expiresTs - $now),
    ];
    if ($includePrivateMeta) {
        $out["user_email"] = $row['user_email'] ?: null;
        $out["image_file"] = $row['image_file'] ?: null;
    }
    return $out;
}

function status_try_gd_compress_under_20kb($binary) {
    if (!function_exists('imagecreatefromstring')) return null;
    $img = @imagecreatefromstring($binary);
    if (!$img) return null;
    $origW = imagesx($img);
    $origH = imagesy($img);
    if ($origW < 1 || $origH < 1 || $origW > 2048 || $origH > 2048 || ($origW * $origH) > 4194304) {
        imagedestroy($img);
        return null;
    }

    // Re-encode starting at high quality so already-small <=20KB images stay sharp
    // while EXIF metadata, polyglot payloads, and trailing bytes are 100% stripped.
    $maxSides = [720, 600, 480, 380, 300, 240, 200];
    $qualities = [84, 76, 68, 56, 44, 34, 24];

    foreach ($maxSides as $maxSide) {
        $scale = min(1.0, $maxSide / max(1, max($origW, $origH)));
        $nw = max(1, (int)round($origW * $scale));
        $nh = max(1, (int)round($origH * $scale));
        $canvas = imagecreatetruecolor($nw, $nh);
        $black = imagecolorallocate($canvas, 0, 0, 0);
        imagefilledrectangle($canvas, 0, 0, $nw, $nh, $black);
        imagecopyresampled($canvas, $img, 0, 0, 0, 0, $nw, $nh, $origW, $origH);

        foreach ($qualities as $q) {
            if (function_exists('imagewebp')) {
                ob_start();
                imagewebp($canvas, null, $q);
                $buf = ob_get_clean();
                if ($buf !== false && strlen($buf) > 0 && strlen($buf) <= GT_STATUS_MAX_IMAGE_BYTES) {
                    imagedestroy($canvas);
                    imagedestroy($img);
                    return ["bytes" => $buf, "ext" => "webp"];
                }
            }
            ob_start();
            imagejpeg($canvas, null, $q);
            $buf = ob_get_clean();
            if ($buf !== false && strlen($buf) > 0 && strlen($buf) <= GT_STATUS_MAX_IMAGE_BYTES) {
                imagedestroy($canvas);
                imagedestroy($img);
                return ["bytes" => $buf, "ext" => "jpg"];
            }
        }
        imagedestroy($canvas);
    }
    imagedestroy($img);
    return null;
}

/**
 * Advanced image security validation + mandatory re-encoding:
 *  1. Magic-byte check via getimagesizefromstring()
 *  2. Cross-check MIME via finfo_buffer() (when fileinfo extension is enabled)
 *  3. Pixel dimension cap (<= 2048x2048 / 4MP) to block decompression bombs
 *  4. Mandatory GD truecolor re-encode to strip EXIF metadata & polyglot payloads
 */
function status_sanitize_and_validate_image($binary) {
    $mimeMap = [
        'image/webp' => 'webp',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    $info = @getimagesizefromstring($binary);
    if (!$info || empty($info['mime'])) {
        status_respond(400, ["status" => "error", "message" => "Uploaded file is not a valid image."]);
    }
    $mime = strtolower((string)$info['mime']);
    if (!isset($mimeMap[$mime])) {
        status_respond(400, ["status" => "error", "message" => "Unsupported image type. Only JPG, PNG, and WebP are allowed."]);
    }
    $w = (int)($info[0] ?? 0);
    $h = (int)($info[1] ?? 0);
    if ($w < 1 || $h < 1 || $w > 2048 || $h > 2048 || ($w * $h) > 4194304) {
        status_respond(400, ["status" => "error", "message" => "Image dimensions are invalid or too large."]);
    }
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = strtolower((string)@finfo_buffer($finfo, $binary));
            @finfo_close($finfo);
            if ($detected !== '' && !isset($mimeMap[$detected])) {
                status_respond(400, ["status" => "error", "message" => "File signature mismatch. Upload rejected."]);
            }
        }
    }

    // Always re-encode through GD when available to destroy polyglot / EXIF payloads
    if (function_exists('imagecreatefromstring')) {
        $clean = status_try_gd_compress_under_20kb($binary);
        if ($clean === null) {
            status_respond(400, ["status" => "error", "message" => "Image could not be safely processed under 20 KB."]);
        }
        return $clean;
    }

    // Fallback when GD is unavailable: still enforce strict <= 20 KB cap
    if (strlen($binary) > GT_STATUS_MAX_IMAGE_BYTES) {
        status_respond(400, ["status" => "error", "message" => "Image must be compressed under 20 KB."]);
    }
    return ["bytes" => $binary, "ext" => $mimeMap[$mime]];
}

// Verify caller identity (Firebase ID token preferred, fallback email+password_hash or verified client uid)
function status_resolve_actor(mysqli $conn, array $data) {
    $jwt = gtGetBearerToken();
    if ($jwt) {
        $payload = gtVerifyFirebaseToken($jwt);
        if ($payload && !empty($payload['sub'])) {
            return [
                "verified" => true,
                "uid" => status_clean_text($payload['sub'], 128),
                "email" => status_clean_text($payload['email'] ?? '', 191),
                "name" => status_clean_text($payload['name'] ?? '', 100),
                "avatar" => status_clean_text($payload['picture'] ?? '', 500),
            ];
        }
    }
    // Email/password account fallback check against users table (if present)
    $email = trim((string)($data['email'] ?? ($_GET['email'] ?? '')));
    $pwdHash = trim((string)($data['password_hash'] ?? ($_GET['password_hash'] ?? '')));
    if ($email !== '' && $pwdHash !== '') {
        $stmt = @$conn->prepare("SELECT id, email, display_name FROM gt_users WHERE email = ? AND password_hash = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("ss", $email, $pwdHash);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && ($u = $res->fetch_assoc())) {
                $stmt->close();
                return [
                    "verified" => true,
                    "uid" => 'email_' . strtolower($u['email']),
                    "email" => status_clean_text($u['email'], 191),
                    "name" => status_clean_text($u['display_name'] ?? '', 100),
                    "avatar" => '',
                ];
            }
            $stmt->close();
        }
    }
    return ["verified" => false, "uid" => '', "email" => '', "name" => '', "avatar" => ''];
}

status_ensure_tables($conn);

// Run automatic throttled 24h cleanup on every API call
status_cleanup_expired($conn, false);

// ── 1. MANUAL / CRON CLEANUP ────────────────────────────────────────────────
if ($action === 'cleanup') {
    $res = status_cleanup_expired($conn, true);
    status_respond(200, array_merge(["status" => "success"], $res));
}

// ── 2. PUBLIC FEED (Cloudflare Edge + PHP File Cache, 60s TTL) ──────────────
if ($action === 'feed' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $viewerUid = status_clean_text($_GET['viewer_uid'] ?? '', 128);

    // When called WITHOUT viewer_uid (default!), serve the shared Cloudflare-cacheable public feed!
    if ($viewerUid === '') {
        $cachePath = status_feed_cache_path();
        $cacheTtl = 60;
        if (is_file($cachePath) && (time() - (int)@filemtime($cachePath)) < $cacheTtl) {
            $cachedRaw = @file_get_contents($cachePath);
            if ($cachedRaw !== false && $cachedRaw !== '') {
                $etag = 'gt-st-' . md5($cachedRaw);
                status_send_cf_public_headers($etag, 30, 60, 120);
                http_response_code(200);
                echo $cachedRaw;
                exit();
            }
        }

        $res = $conn->query(
            "SELECT * FROM gt_statuses
             WHERE expires_at > NOW() AND is_private = 0
             ORDER BY created_at ASC"
        );
        $groupsByUid = [];
        $totalActive = 0;
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $item = status_format_row($row, false);
                $item['view_count'] = null; // Strictly hidden in public feed
                $item['like_count'] = null;
                $item['viewed'] = false;
                $totalActive++;
                $uid = $item['user_uid'];
                if (!isset($groupsByUid[$uid])) {
                    $groupsByUid[$uid] = [
                        "user_uid" => $uid,
                        "user_name" => $item['user_name'],
                        "user_avatar" => $item['user_avatar'],
                        "statuses" => [],
                        "has_unviewed" => true,
                        "has_music" => false,
                        "is_official" => !empty($item['is_official']),
                        "latest_at" => $item['created_at'],
                        "latest_ts" => strtotime($item['created_at']) ?: 0,
                    ];
                }
                $groupsByUid[$uid]['statuses'][] = $item;
                if ($item['song'] !== null) $groupsByUid[$uid]['has_music'] = true;
                $ts = strtotime($item['created_at']) ?: 0;
                if ($ts >= $groupsByUid[$uid]['latest_ts']) {
                    $groupsByUid[$uid]['latest_ts'] = $ts;
                    $groupsByUid[$uid]['latest_at'] = $item['created_at'];
                    $groupsByUid[$uid]['user_name'] = $item['user_name'];
                    if ($item['user_avatar']) $groupsByUid[$uid]['user_avatar'] = $item['user_avatar'];
                }
            }
        }
        $groups = array_values($groupsByUid);
        // Official GanaTube status ALWAYS #1, then time-wise oldest first
        usort($groups, function($a, $b) {
            if (!empty($a['is_official']) !== !empty($b['is_official'])) {
                return !empty($a['is_official']) ? -1 : 1;
            }
            $aFirst = !empty($a['statuses'][0]['created_at']) ? (strtotime($a['statuses'][0]['created_at']) ?: 0) : $a['latest_ts'];
            $bFirst = !empty($b['statuses'][0]['created_at']) ? (strtotime($b['statuses'][0]['created_at']) ?: 0) : $b['latest_ts'];
            return $aFirst <=> $bFirst;
        });
        foreach ($groups as &$g) {
            unset($g['latest_ts']);
        }
        $json = json_encode([
            "status" => "success",
            "groups" => $groups,
            "total_active" => $totalActive,
            "cached_at" => time(),
        ]);
        if ($json !== false) {
            @file_put_contents($cachePath, $json, LOCK_EX);
            $etag = 'gt-st-' . md5($json);
            status_send_cf_public_headers($etag, 30, 60, 120);
            http_response_code(200);
            echo $json;
            exit();
        }
        status_respond(500, ["status" => "error", "message" => "Could not encode feed."]);
    }

    // Legacy fallback when viewer_uid is explicitly passed
    header("Cache-Control: private, max-age=15");
    $stmt = $conn->prepare(
        "SELECT * FROM gt_statuses
         WHERE expires_at > NOW() AND (is_private = 0 OR user_uid = ?)
         ORDER BY created_at ASC"
    );
    $stmt->bind_param("s", $viewerUid);
    $stmt->execute();
    $res = $stmt->get_result();

    $viewedMap = [];
    if ($viewerUid !== '') {
        $vStmt = @$conn->prepare("SELECT status_id FROM gt_status_views WHERE viewer_uid = ?");
        if ($vStmt) {
            $vStmt->bind_param("s", $viewerUid);
            $vStmt->execute();
            $vRes = $vStmt->get_result();
            while ($vr = $vRes->fetch_assoc()) {
                $viewedMap[(int)$vr['status_id']] = true;
            }
            $vStmt->close();
        }
    }

    $groupsByUid = [];
    $allStatuses = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $item = status_format_row($row, false);
            $isOwn = ($viewerUid !== '' && $item['user_uid'] === $viewerUid);
            // Views are strictly visible ONLY to the status owner
            if (!$isOwn) {
                $item['view_count'] = null;
            }
            $item['viewed'] = isset($viewedMap[$item['id']]);
            $allStatuses[] = $item;
            $uid = $item['user_uid'];
            if (!isset($groupsByUid[$uid])) {
                $groupsByUid[$uid] = [
                    "user_uid" => $uid,
                    "user_name" => $item['user_name'],
                    "user_avatar" => $item['user_avatar'],
                    "statuses" => [],
                    "has_unviewed" => false,
                    "has_music" => false,
                    "latest_at" => $item['created_at'],
                    "latest_ts" => strtotime($item['created_at']) ?: 0,
                ];
            }
            $groupsByUid[$uid]['statuses'][] = $item;
            if (!$item['viewed']) $groupsByUid[$uid]['has_unviewed'] = true;
            if ($item['song'] !== null) $groupsByUid[$uid]['has_music'] = true;
            $ts = strtotime($item['created_at']) ?: 0;
            if ($ts >= $groupsByUid[$uid]['latest_ts']) {
                $groupsByUid[$uid]['latest_ts'] = $ts;
                $groupsByUid[$uid]['latest_at'] = $item['created_at'];
                $groupsByUid[$uid]['user_name'] = $item['user_name'];
                if ($item['user_avatar']) $groupsByUid[$uid]['user_avatar'] = $item['user_avatar'];
            }
        }
    }
    if ($stmt) $stmt->close();

    // Sort: caller's own group first, then time-wise oldest first (jisne pehle dala uska pehle)
    $groups = array_values($groupsByUid);
    usort($groups, function($a, $b) use ($viewerUid) {
        if ($viewerUid !== '') {
            if ($a['user_uid'] === $viewerUid && $b['user_uid'] !== $viewerUid) return -1;
            if ($b['user_uid'] === $viewerUid && $a['user_uid'] !== $viewerUid) return 1;
        }
        $aFirst = !empty($a['statuses'][0]['created_at']) ? (strtotime($a['statuses'][0]['created_at']) ?: 0) : $a['latest_ts'];
        $bFirst = !empty($b['statuses'][0]['created_at']) ? (strtotime($b['statuses'][0]['created_at']) ?: 0) : $b['latest_ts'];
        return $aFirst <=> $bFirst;
    });
    foreach ($groups as &$g) {
        unset($g['latest_ts']);
    }

    status_respond(200, [
        "status" => "success",
        "groups" => $groups,
        "total_active" => count($allStatuses),
    ]);
}

// ── 2B. LOGGED-IN USER META (own private + owner view counts + viewed IDs) ──
if ($action === 'my_meta' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $viewerUid = status_clean_text($_GET['viewer_uid'] ?? '', 128);
    if ($viewerUid === '') {
        status_respond(200, ["status" => "success", "my_statuses" => [], "viewed_ids" => []]);
    }
    header("Cache-Control: private, max-age=20");

    $myStatuses = [];
    $stmt = $conn->prepare("SELECT * FROM gt_statuses WHERE user_uid = ? AND expires_at > NOW() ORDER BY created_at ASC");
    if ($stmt) {
        $stmt->bind_param("s", $viewerUid);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $item = status_format_row($row, false);
            $item['viewed'] = true;
            $myStatuses[] = $item;
        }
        $stmt->close();
    }

    $viewedIds = [];
    $vStmt = @$conn->prepare("SELECT status_id FROM gt_status_views WHERE viewer_uid = ?");
    if ($vStmt) {
        $vStmt->bind_param("s", $viewerUid);
        $vStmt->execute();
        $vRes = $vStmt->get_result();
        while ($vr = $vRes->fetch_assoc()) {
            $viewedIds[] = (int)$vr['status_id'];
        }
        $vStmt->close();
    }

    $likedIds = [];
    $lStmt = @$conn->prepare("SELECT status_id FROM gt_status_likes WHERE user_uid = ?");
    if ($lStmt) {
        $lStmt->bind_param("s", $viewerUid);
        $lStmt->execute();
        $lRes = $lStmt->get_result();
        while ($lr = $lRes->fetch_assoc()) {
            $likedIds[] = (int)$lr['status_id'];
        }
        $lStmt->close();
    }

    status_respond(200, [
        "status" => "success",
        "my_statuses" => $myStatuses,
        "viewed_ids" => $viewedIds,
        "liked_ids" => $likedIds,
    ]);
}

// ── 3. CREATE STATUS (Text or <=20KB Image, NO Video, NO Links) ─────────────
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $actor = status_resolve_actor($conn, $data);
    // Reject mismatched client uid on verified actor
    $uid = $actor['verified'] ? $actor['uid'] : status_clean_text($data['user_uid'] ?? '', 128);
    if ($uid === '') {
        status_respond(401, ["status" => "error", "message" => "Please sign in to post a status."]);
    }
    $userName = status_clean_text($data['user_name'] ?? ($actor['name'] ?: 'User'), 100);
    if ($userName === '') $userName = 'User';
    $userAvatar = status_clean_text($data['user_avatar'] ?? $actor['avatar'], 500);
    if ($userAvatar !== '' && !preg_match('/^https?:\/\//i', $userAvatar)) $userAvatar = '';
    $userEmail = status_clean_text($actor['email'] ?: ($data['user_email'] ?? ''), 191);

    // Rate limit per user (max 10 active statuses in 24h)
    $cntStmt = $conn->prepare("SELECT COUNT(*) AS c FROM gt_statuses WHERE user_uid = ? AND expires_at > NOW()");
    $cntStmt->bind_param("s", $uid);
    $cntStmt->execute();
    $cntRow = $cntStmt->get_result()->fetch_assoc();
    $cntStmt->close();
    if (((int)($cntRow['c'] ?? 0)) >= GT_STATUS_MAX_PER_USER) {
        status_respond(429, ["status" => "error", "message" => "Maximum " . GT_STATUS_MAX_PER_USER . " active statuses allowed per 24 hours. Delete an older status first."]);
    }

    $rawMediaType = strtolower(trim((string)($data['media_type'] ?? 'text')));
    $mediaType = in_array($rawMediaType, ['text', 'image', 'youtube'], true) ? $rawMediaType : 'text';
    $textContent = $mediaType === 'youtube' ? '' : status_clean_text($data['text_content'] ?? '', 280);

    // Strict link blocker (text/image captions only; youtube videoId validated strictly below)
    if ($mediaType !== 'youtube' && status_has_link($textContent)) {
        status_respond(400, ["status" => "error", "message" => "Links and URLs are not allowed in GanaTube Status."]);
    }

    if ($mediaType === 'text' && $textContent === '') {
        status_respond(400, ["status" => "error", "message" => "Please write something for your status."]);
    }

    $allowedFonts = ['modern', 'classic', 'typewriter', 'strong', 'script', 'pop'];
    $textFont = in_array($data['text_font'] ?? 'modern', $allowedFonts, true) ? $data['text_font'] : 'modern';

    $allowedAligns = ['left', 'center', 'right'];
    $textAlign = in_array($data['text_align'] ?? 'center', $allowedAligns, true) ? $data['text_align'] : 'center';

    $allowedStyles = ['plain', 'highlight', 'outline'];
    $textStyle = in_array($data['text_style'] ?? 'plain', $allowedStyles, true) ? $data['text_style'] : 'plain';

    $allowedColors = ['#FFFFFF', '#0A0A0A', '#F50919', '#FBBF24', '#38BDF8', '#34D399', '#FB923C', '#A3E635'];
    $rawColor = strtoupper(trim((string)($data['text_color'] ?? '#FFFFFF')));
    $textColor = in_array($rawColor, $allowedColors, true) ? $rawColor : '#FFFFFF';

    $allowedBgs = ['amoled', 'slate', 'crimson', 'ocean', 'emerald', 'amber', 'charcoal', 'teal', 'cobalt', 'sunset', 'forest', 'copper'];
    $bgPreset = in_array($data['bg_preset'] ?? 'amoled', $allowedBgs, true) ? $data['bg_preset'] : 'amoled';

    // Handle Image Upload (NO Video, strictly <= 20 KB)
    $savedImageFile = null;
    $savedImageBytes = 0;
    if ($mediaType === 'image') {
        $rawDataUrl = trim((string)($data['image_data'] ?? ''));
        if ($rawDataUrl === '') {
            status_respond(400, ["status" => "error", "message" => "No image data received."]);
        }
        if (stripos($rawDataUrl, 'data:video/') === 0) {
            status_respond(400, ["status" => "error", "message" => "Videos are not allowed in Status. Only compressed photos and text are allowed."]);
        }
        if (!preg_match('/^data:image\/(webp|jpeg|jpg|png);base64,([A-Za-z0-9+\/=]+)$/i', $rawDataUrl, $m)) {
            status_respond(400, ["status" => "error", "message" => "Only JPG, PNG, or WebP images are allowed. Video, GIF, and SVG are blocked."]);
        }
        if (strlen($m[2]) > GT_STATUS_MAX_RAW_BYTES) {
            status_respond(400, ["status" => "error", "message" => "Image payload is too large. Please compress under 20 KB."]);
        }
        $binary = base64_decode($m[2], true);
        if ($binary === false || strlen($binary) === 0) {
            status_respond(400, ["status" => "error", "message" => "Invalid image encoding."]);
        }
        // Advanced magic-byte + finfo + dimension cap + mandatory GD re-encode
        $sanitized = status_sanitize_and_validate_image($binary);
        $finalBytes = $sanitized['bytes'];
        $finalExt = $sanitized['ext'];

        if (!status_ensure_upload_dir()) {
            status_respond(500, ["status" => "error", "message" => "Server could not prepare status upload folder."]);
        }
        $savedImageFile = 'st_' . bin2hex(random_bytes(10)) . '.' . $finalExt;
        $savedImageBytes = strlen($finalBytes);
        if (@file_put_contents(GT_STATUS_UPLOAD_DIR . $savedImageFile, $finalBytes, LOCK_EX) === false) {
            status_respond(500, ["status" => "error", "message" => "Failed to store compressed status image."]);
        }
    }

    // Optional attached song (from YouTube Music search)
    $songVideoId = null;
    $songTitle = null;
    $songArtist = null;
    $songThumb = null;
    $songDuration = 0;
    $songStartSec = 0;
    $songClipSec = 15;
    if (is_array($data['song'] ?? null) && !empty($data['song']['videoId'])) {
        $vid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$data['song']['videoId']);
        if ($vid !== '' && strlen($vid) <= 32) {
            $songVideoId = $vid;
            $songTitle = status_clean_text($data['song']['title'] ?? '', 200);
            $songArtist = status_clean_text($data['song']['artist'] ?? ($data['song']['channelTitle'] ?? ''), 160);
            $thumb = status_clean_text($data['song']['thumbnail'] ?? '', 500);
            $songThumb = preg_match('/^https?:\/\//i', $thumb) ? $thumb : '';
            $songDuration = max(0, min(36000, (int)($data['song']['duration'] ?? 0)));
            $songClipSec = max(GT_STATUS_MIN_CLIP_SEC, min(GT_STATUS_MAX_CLIP_SEC, (int)($data['song']['clipSec'] ?? 15)));
            $maxStart = $songDuration > $songClipSec ? ($songDuration - $songClipSec) : 0;
            $songStartSec = max(0, min($maxStart > 0 ? $maxStart : 3600, (int)($data['song']['startSec'] ?? 0)));
        }
    }
    if ($mediaType === 'youtube' && !$songVideoId) {
        status_respond(400, ["status" => "error", "message" => "Please paste a valid YouTube video URL first."]);
    }

    $isPrivate = !empty($data['is_private']) ? 1 : 0;
    $ttl = GT_STATUS_TTL_HOURS;

    $stmt = $conn->prepare(
        "INSERT INTO gt_statuses (
            user_uid, user_name, user_avatar, user_email,
            media_type, text_content, text_font, text_color, text_align, text_style, bg_preset,
            image_file, image_bytes,
            song_video_id, song_title, song_artist, song_thumbnail, song_duration, song_start_sec, song_clip_sec,
            is_private, expires_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))"
    );
    if (!$stmt) {
        if ($savedImageFile) status_delete_image_file($savedImageFile);
        status_respond(500, ["status" => "error", "message" => "Database error while saving status."]);
    }
    $avatarVal = $userAvatar !== '' ? $userAvatar : null;
    $emailVal = $userEmail !== '' ? $userEmail : null;
    $textVal = $textContent !== '' ? $textContent : null;
    $stmt->bind_param(
        "ssssssssssssissssiiiii",
        $uid, $userName, $avatarVal, $emailVal,
        $mediaType, $textVal, $textFont, $textColor, $textAlign, $textStyle, $bgPreset,
        $savedImageFile, $savedImageBytes,
        $songVideoId, $songTitle, $songArtist, $songThumb, $songDuration, $songStartSec, $songClipSec,
        $isPrivate, $ttl
    );
    if (!$stmt->execute()) {
        $stmt->close();
        if ($savedImageFile) status_delete_image_file($savedImageFile);
        status_respond(500, ["status" => "error", "message" => "Could not create status."]);
    }
    $newId = (int)$stmt->insert_id;
    $stmt->close();

    // Update persistent daily & creator analytics aggregates (survive 24h auto-delete)
    $isText = $mediaType === 'text' ? 1 : 0;
    $isImg = $mediaType === 'image' ? 1 : 0;
    $hasMusic = $songVideoId !== null ? 1 : 0;
    @$conn->query(
        "INSERT INTO gt_status_analytics_daily (stat_date, total_created, text_created, image_created, music_created, total_views)
         VALUES (CURDATE(), 1, $isText, $isImg, $hasMusic, 0)
         ON DUPLICATE KEY UPDATE
           total_created = total_created + 1,
           text_created = text_created + $isText,
           image_created = image_created + $isImg,
           music_created = music_created + $hasMusic"
    );
    $uStmt = @$conn->prepare(
        "INSERT INTO gt_status_analytics_users (user_uid, user_name, user_avatar, user_email, total_created, text_created, image_created, music_created, total_views, last_created_at)
         VALUES (?, ?, ?, ?, 1, ?, ?, ?, 0, NOW())
         ON DUPLICATE KEY UPDATE
           user_name = VALUES(user_name),
           user_avatar = COALESCE(VALUES(user_avatar), user_avatar),
           user_email = COALESCE(VALUES(user_email), user_email),
           total_created = total_created + 1,
           text_created = text_created + $isText,
           image_created = image_created + $isImg,
           music_created = music_created + $hasMusic,
           last_created_at = NOW()"
    );
    if ($uStmt) {
        $uStmt->bind_param("ssssiii", $uid, $userName, $avatarVal, $emailVal, $isText, $isImg, $hasMusic);
        $uStmt->execute();
        $uStmt->close();
    }

    $rowRes = $conn->query("SELECT * FROM gt_statuses WHERE id = $newId LIMIT 1");
    $created = $rowRes ? $rowRes->fetch_assoc() : null;
    status_invalidate_feed_cache();
    status_respond(201, [
        "status" => "success",
        "item" => $created ? status_format_row($created, false) : null,
    ]);
}

// ── 4. RECORD VIEW (Counts guests & every repeat watch; ignores owner self-view) ──
if ($action === 'view' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $statusId = (int)($data['id'] ?? 0);
    if ($statusId <= 0) {
        status_respond(200, ["status" => "success"]);
    }
    $rawUid = status_clean_text($data['viewer_uid'] ?? '', 128);
    $isGuest = !empty($data['is_guest']) || $rawUid === '' || strpos($rawUid, 'guest_') === 0;
    $viewerUid = $rawUid !== '' ? $rawUid : 'guest';
    $viewerName = $isGuest ? 'Guest' : status_clean_text($data['viewer_name'] ?? 'User', 100);
    if ($viewerName === '') $viewerName = $isGuest ? 'Guest' : 'User';
    $viewerAvatar = $isGuest ? '' : status_clean_text($data['viewer_avatar'] ?? '', 500);
    if ($viewerAvatar !== '' && !preg_match('/^https?:\/\//i', $viewerAvatar)) $viewerAvatar = '';

    // Check owner so owner's own views don't inflate view_count
    $ownerUid = '';
    $oStmt = @$conn->prepare("SELECT user_uid FROM gt_statuses WHERE id = ? LIMIT 1");
    if ($oStmt) {
        $oStmt->bind_param("i", $statusId);
        $oStmt->execute();
        $oRow = $oStmt->get_result()->fetch_assoc();
        $oStmt->close();
        if (!$oRow) status_respond(200, ["status" => "success"]);
        $ownerUid = (string)$oRow['user_uid'];
    }
    if (!$isGuest && $ownerUid !== '' && $ownerUid === $viewerUid) {
        status_respond(200, ["status" => "success"]);
    }

    // ALWAYS increment view count (repeat views & guest views both count!)
    @$conn->query("UPDATE gt_statuses SET view_count = view_count + 1 WHERE id = $statusId");
    @$conn->query(
        "INSERT INTO gt_status_analytics_daily (stat_date, total_views) VALUES (CURDATE(), 1)
         ON DUPLICATE KEY UPDATE total_views = total_views + 1"
    );
    if ($ownerUid !== '') {
        $uvStmt = @$conn->prepare("UPDATE gt_status_analytics_users SET total_views = total_views + 1 WHERE user_uid = ?");
        if ($uvStmt) {
            $uvStmt->bind_param("s", $ownerUid);
            $uvStmt->execute();
            $uvStmt->close();
        }
    }

    // Keep owner's "Viewed by" list clean (upsert latest viewed_at per viewer)
    $vAvVal = $viewerAvatar !== '' ? $viewerAvatar : null;
    $stmt = @$conn->prepare(
        "INSERT INTO gt_status_views (status_id, viewer_uid, viewer_name, viewer_avatar, viewed_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE
           viewer_name = VALUES(viewer_name),
           viewer_avatar = COALESCE(VALUES(viewer_avatar), viewer_avatar),
           viewed_at = NOW()"
    );
    if ($stmt) {
        $stmt->bind_param("isss", $statusId, $viewerUid, $viewerName, $vAvVal);
        $stmt->execute();
        $stmt->close();
    }
    status_respond(200, ["status" => "success"]);
}

// ── 4B. OWNER VIEWERS LIST (strictly owner only) ────────────────────────────
if ($action === 'viewers' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $statusId = (int)($_GET['id'] ?? 0);
    $uid = status_clean_text($_GET['user_uid'] ?? '', 128);
    if ($statusId <= 0 || $uid === '') {
        status_respond(400, ["status" => "error", "message" => "Status ID and user identity required."]);
    }
    $stmt = $conn->prepare("SELECT user_uid, view_count, like_count FROM gt_statuses WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $statusId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) status_respond(404, ["status" => "error", "message" => "Status not found."]);
    if ($row['user_uid'] !== $uid) status_respond(403, ["status" => "error", "message" => "Only the uploader can view status viewers."]);

    $likedMap = [];
    $lStmt = @$conn->prepare("SELECT user_uid, user_name, user_avatar, created_at FROM gt_status_likes WHERE status_id = ? ORDER BY created_at DESC LIMIT 50");
    if ($lStmt) {
        $lStmt->bind_param("i", $statusId);
        $lStmt->execute();
        $lRes = $lStmt->get_result();
        while ($lr = $lRes->fetch_assoc()) {
            $likedMap[$lr['user_uid']] = [
                "viewer_uid" => $lr['user_uid'],
                "viewer_name" => $lr['user_name'] ?: 'User',
                "viewer_avatar" => $lr['user_avatar'] ?: null,
                "viewed_at" => date('c', strtotime($lr['created_at']) ?: time()),
                "liked" => true,
            ];
        }
        $lStmt->close();
    }

    $totalViewers = 0;
    $cStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM gt_status_views WHERE status_id = ?");
    if ($cStmt) {
        $cStmt->bind_param("i", $statusId);
        $cStmt->execute();
        $cRow = $cStmt->get_result()->fetch_assoc();
        $totalViewers = (int)($cRow['cnt'] ?? 0);
        $cStmt->close();
    }

    $viewers = [];
    $seenUids = [];
    $vStmt = $conn->prepare("SELECT viewer_uid, viewer_name, viewer_avatar, viewed_at FROM gt_status_views WHERE status_id = ? ORDER BY viewed_at DESC LIMIT 50");
    $vStmt->bind_param("i", $statusId);
    $vStmt->execute();
    $vRes = $vStmt->get_result();
    while ($vr = $vRes->fetch_assoc()) {
        $vuid = $vr['viewer_uid'];
        $seenUids[$vuid] = true;
        $viewers[] = [
            "viewer_uid" => $vuid,
            "viewer_name" => $vr['viewer_name'] ?: 'User',
            "viewer_avatar" => $vr['viewer_avatar'] ?: null,
            "viewed_at" => date('c', strtotime($vr['viewed_at']) ?: time()),
            "liked" => isset($likedMap[$vuid]),
        ];
    }
    $vStmt->close();
    // Include any likers not already in the top 50 viewers list (capped at 50 total displayed)
    foreach ($likedMap as $luid => $lEntry) {
        if (!isset($seenUids[$luid]) && count($viewers) < 50) {
            array_unshift($viewers, $lEntry);
        }
    }
    $remaining = max(0, $totalViewers - count($viewers));
    status_respond(200, [
        "status" => "success",
        "view_count" => (int)$row['view_count'],
        "like_count" => (int)($row['like_count'] ?? count($likedMap)),
        "total_viewers" => $totalViewers,
        "remaining_viewers" => $remaining,
        "viewers" => $viewers,
    ]);
}

// ── 4C. HEART / LIKE STATUS (toggle for logged-in users; auto-deletes with status) ──
if ($action === 'like' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $statusId = (int)($data['id'] ?? 0);
    if ($statusId <= 0) {
        status_respond(400, ["status" => "error", "message" => "Status ID required."]);
    }
    $actor = status_resolve_actor($conn, $data);
    $uid = $actor['verified'] ? $actor['uid'] : status_clean_text($data['user_uid'] ?? '', 128);
    if ($uid === '') {
        status_respond(401, ["status" => "error", "message" => "Please sign in to like a status."]);
    }
    $isGuest = strpos($uid, 'guest_') === 0;
    $userName = $isGuest ? 'Guest' : status_clean_text($data['user_name'] ?? ($actor['name'] ?: 'User'), 100);
    if ($userName === '') $userName = $isGuest ? 'Guest' : 'User';
    $rawAvatar = $isGuest ? '' : status_clean_text($data['user_avatar'] ?? $actor['avatar'], 500);
    $avatarVal = ($rawAvatar !== '' && preg_match('/^https?:\/\//i', $rawAvatar)) ? $rawAvatar : null;

    // Ensure status still exists (not expired/deleted)
    $chk = $conn->prepare("SELECT id FROM gt_statuses WHERE id = ? AND expires_at > NOW() LIMIT 1");
    $chk->bind_param("i", $statusId);
    $chk->execute();
    $exists = $chk->get_result()->num_rows > 0;
    $chk->close();
    if (!$exists) {
        status_respond(404, ["status" => "error", "message" => "Status no longer exists."]);
    }

    // Check if already liked
    $existingStmt = $conn->prepare("SELECT id FROM gt_status_likes WHERE status_id = ? AND user_uid = ? LIMIT 1");
    $existingStmt->bind_param("is", $statusId, $uid);
    $existingStmt->execute();
    $alreadyLiked = $existingStmt->get_result()->num_rows > 0;
    $existingStmt->close();

    $explicitLike = isset($data['liked']) ? (bool)$data['liked'] : !$alreadyLiked;

    if ($explicitLike && !$alreadyLiked) {
        $ins = $conn->prepare("INSERT IGNORE INTO gt_status_likes (status_id, user_uid, user_name, user_avatar) VALUES (?, ?, ?, ?)");
        if ($ins) {
            $ins->bind_param("isss", $statusId, $uid, $userName, $avatarVal);
            $ins->execute();
            $ins->close();
        }
        @$conn->query("UPDATE gt_statuses SET like_count = like_count + 1 WHERE id = $statusId");
        $likedNow = true;
    } elseif (!$explicitLike && $alreadyLiked) {
        $del = $conn->prepare("DELETE FROM gt_status_likes WHERE status_id = ? AND user_uid = ?");
        if ($del) {
            $del->bind_param("is", $statusId, $uid);
            $del->execute();
            $del->close();
        }
        @$conn->query("UPDATE gt_statuses SET like_count = GREATEST(0, like_count - 1) WHERE id = $statusId");
        $likedNow = false;
    } else {
        $likedNow = $alreadyLiked;
    }

    $cntRes = @$conn->query("SELECT like_count FROM gt_statuses WHERE id = $statusId LIMIT 1");
    $cntRow = $cntRes ? $cntRes->fetch_assoc() : null;
    status_respond(200, [
        "status" => "success",
        "liked" => $likedNow,
        "like_count" => (int)($cntRow['like_count'] ?? 0),
    ]);
}

// ── 5. OWNER DELETE ─────────────────────────────────────────────────────────
if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $statusId = (int)($data['id'] ?? 0);
    $actor = status_resolve_actor($conn, $data);
    // Reject mismatched client uid on verified actor
    $uid = $actor['verified'] ? $actor['uid'] : status_clean_text($data['user_uid'] ?? '', 128);
    if ($statusId <= 0 || $uid === '') {
        status_respond(400, ["status" => "error", "message" => "Status ID and user identity required."]);
    }
    $stmt = $conn->prepare("SELECT image_file, user_uid FROM gt_statuses WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $statusId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) status_respond(404, ["status" => "error", "message" => "Status not found."]);
    if ($row['user_uid'] !== $uid) status_respond(403, ["status" => "error", "message" => "You can only delete your own status."]);

    $freed = !empty($row['image_file']) ? status_delete_image_file($row['image_file']) : 0;
    @$conn->query("DELETE FROM gt_status_views WHERE status_id = $statusId");
    @$conn->query("DELETE FROM gt_status_likes WHERE status_id = $statusId");
    @$conn->query("DELETE FROM gt_statuses WHERE id = $statusId");
    status_invalidate_feed_cache();
    status_respond(200, ["status" => "success", "freed_bytes" => $freed]);
}

// ── 6. OWNER PRIVACY TOGGLE ─────────────────────────────────────────────────
if ($action === 'toggle_privacy' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $statusId = (int)($data['id'] ?? 0);
    $actor = status_resolve_actor($conn, $data);
    // Reject mismatched client uid on verified actor
    $uid = $actor['verified'] ? $actor['uid'] : status_clean_text($data['user_uid'] ?? '', 128);
    if ($statusId <= 0 || $uid === '') {
        status_respond(400, ["status" => "error", "message" => "Status ID and user identity required."]);
    }
    $stmt = $conn->prepare("SELECT user_uid, is_private FROM gt_statuses WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $statusId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) status_respond(404, ["status" => "error", "message" => "Status not found."]);
    if ($row['user_uid'] !== $uid) status_respond(403, ["status" => "error", "message" => "Not allowed."]);

    $newVal = isset($data['is_private']) ? (!empty($data['is_private']) ? 1 : 0) : (((int)$row['is_private']) === 1 ? 0 : 1);
    @$conn->query("UPDATE gt_statuses SET is_private = $newVal WHERE id = $statusId");
    status_invalidate_feed_cache();
    status_respond(200, ["status" => "success", "is_private" => $newVal === 1]);
}

// ── 6B. SYNC USER PROFILE AVATAR / NAME TO ACTIVE STATUSES ──────────────────
if ($action === 'sync_profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $actor = status_resolve_actor($conn, $data);
    $uid = $actor['verified'] ? $actor['uid'] : status_clean_text($data['user_uid'] ?? '', 128);
    if ($uid === '') {
        status_respond(400, ["status" => "error", "message" => "User identity required."]);
    }
    $userName = status_clean_text($data['user_name'] ?? '', 100);
    $rawAvatar = trim((string)($data['user_avatar'] ?? ''));
    $avatarVal = ($rawAvatar !== '' && preg_match('/^https?:\/\//i', $rawAvatar)) ? status_clean_text($rawAvatar, 500) : null;

    if ($userName !== '') {
        $stmt = @$conn->prepare("UPDATE gt_statuses SET user_name = ?, user_avatar = ? WHERE user_uid = ? AND expires_at > NOW()");
        if ($stmt) {
            $stmt->bind_param("sss", $userName, $avatarVal, $uid);
            $stmt->execute();
            $stmt->close();
        }
        $uStmt = @$conn->prepare("UPDATE gt_status_analytics_users SET user_name = ?, user_avatar = ? WHERE user_uid = ?");
        if ($uStmt) {
            $uStmt->bind_param("sss", $userName, $avatarVal, $uid);
            $uStmt->execute();
            $uStmt->close();
        }
    } else {
        $stmt = @$conn->prepare("UPDATE gt_statuses SET user_avatar = ? WHERE user_uid = ? AND expires_at > NOW()");
        if ($stmt) {
            $stmt->bind_param("ss", $avatarVal, $uid);
            $stmt->execute();
            $stmt->close();
        }
        $uStmt = @$conn->prepare("UPDATE gt_status_analytics_users SET user_avatar = ? WHERE user_uid = ?");
        if ($uStmt) {
            $uStmt->bind_param("ss", $avatarVal, $uid);
            $uStmt->execute();
            $uStmt->close();
        }
    }
    status_invalidate_feed_cache();
    status_respond(200, ["status" => "success", "user_avatar" => $avatarVal]);
}

// ── 7. ADMIN OVERVIEW (GTAnalytic) ──────────────────────────────────────────
if ($action === 'admin_overview') {
    status_require_admin($conn, $data);
    $cleanupReport = status_cleanup_expired($conn, true);

    $rows = [];
    $stats = [
        "total" => 0,
        "public_count" => 0,
        "private_count" => 0,
        "image_count" => 0,
        "text_count" => 0,
        "with_music_count" => 0,
        "total_bytes" => 0,
        "total_views" => 0,
    ];
    $res = @$conn->query("SELECT * FROM gt_statuses ORDER BY created_at DESC LIMIT 500");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $item = status_format_row($row, true);
            $rows[] = $item;
            $stats['total']++;
            if ($item['is_private']) $stats['private_count']++; else $stats['public_count']++;
            if ($item['media_type'] === 'image') $stats['image_count']++; else $stats['text_count']++;
            if ($item['song'] !== null) $stats['with_music_count']++;
            $stats['total_bytes'] += (int)$item['image_bytes'];
            $stats['total_views'] += (int)$item['view_count'];
        }
    }

    // Persistent analytics: daily breakdown (last 30 days) + top creators leaderboard
    $daily = [];
    $allTimeTotal = 0;
    $allTimeTexts = 0;
    $allTimeImages = 0;
    $allTimeMusic = 0;
    $allTimeViews = 0;
    $todayStr = date('Y-m-d');
    $todayTotal = 0;

    $sumRes = @$conn->query("SELECT COALESCE(SUM(total_created),0) AS tc, COALESCE(SUM(text_created),0) AS tx, COALESCE(SUM(image_created),0) AS im, COALESCE(SUM(music_created),0) AS mu, COALESCE(SUM(total_views),0) AS tv FROM gt_status_analytics_daily");
    if ($sumRes && ($sr = $sumRes->fetch_assoc())) {
        $allTimeTotal = (int)$sr['tc'];
        $allTimeTexts = (int)$sr['tx'];
        $allTimeImages = (int)$sr['im'];
        $allTimeMusic = (int)$sr['mu'];
        $allTimeViews = (int)$sr['tv'];
    }

    $dailyRes = @$conn->query("SELECT * FROM gt_status_analytics_daily ORDER BY stat_date DESC LIMIT 30");
    if ($dailyRes) {
        while ($dr = $dailyRes->fetch_assoc()) {
            $entry = [
                "date" => $dr['stat_date'],
                "total" => (int)$dr['total_created'],
                "text" => (int)$dr['text_created'],
                "image" => (int)$dr['image_created'],
                "music" => (int)$dr['music_created'],
                "views" => (int)$dr['total_views'],
            ];
            if ($dr['stat_date'] === $todayStr) {
                $todayTotal = $entry['total'];
            }
            $daily[] = $entry;
        }
    }
    $daily = array_reverse($daily);

    $topCreators = [];
    $topRes = @$conn->query("SELECT * FROM gt_status_analytics_users ORDER BY total_created DESC, total_views DESC LIMIT 30");
    if ($topRes) {
        while ($tr = $topRes->fetch_assoc()) {
            $topCreators[] = [
                "user_uid" => $tr['user_uid'],
                "user_name" => $tr['user_name'],
                "user_avatar" => $tr['user_avatar'] ?: null,
                "user_email" => $tr['user_email'] ?: null,
                "total_created" => (int)$tr['total_created'],
                "text_created" => (int)$tr['text_created'],
                "image_created" => (int)$tr['image_created'],
                "music_created" => (int)$tr['music_created'],
                "total_views" => (int)$tr['total_views'],
                "last_created_at" => date('c', strtotime($tr['last_created_at']) ?: time()),
            ];
        }
    }

    // Backfill display values if statuses existed before aggregate tables were created
    if ($allTimeTotal < $stats['total']) $allTimeTotal = $stats['total'];
    if ($allTimeViews < $stats['total_views']) $allTimeViews = $stats['total_views'];
    if ($allTimeMusic < $stats['with_music_count']) $allTimeMusic = $stats['with_music_count'];
    if ($allTimeImages < $stats['image_count']) $allTimeImages = $stats['image_count'];
    if ($allTimeTexts < $stats['text_count']) $allTimeTexts = $stats['text_count'];

    $stats['all_time_total'] = $allTimeTotal;
    $stats['today_total'] = $todayTotal;
    $stats['all_time_views'] = $allTimeViews;
    $stats['all_time_music'] = $allTimeMusic;
    $stats['all_time_images'] = $allTimeImages;
    $stats['all_time_texts'] = $allTimeTexts;
    $stats['unique_creators'] = count($topCreators);

    status_respond(200, [
        "status" => "success",
        "stats" => $stats,
        "statuses" => $rows,
        "analytics" => [
            "daily" => $daily,
            "top_creators" => $topCreators,
        ],
        "cleanup" => $cleanupReport,
    ]);
}

// ── 8. ADMIN SET PRIVATE / PUBLIC ───────────────────────────────────────────
if ($action === 'admin_set_privacy' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    status_require_admin($conn, $data);
    $statusId = (int)($data['id'] ?? 0);
    if ($statusId <= 0) status_respond(400, ["status" => "error", "message" => "Status ID required."]);
    $isPrivate = !empty($data['is_private']) ? 1 : 0;
    $stmt = $conn->prepare("UPDATE gt_statuses SET is_private = ? WHERE id = ?");
    $stmt->bind_param("ii", $isPrivate, $statusId);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    status_invalidate_feed_cache();
    status_respond(200, ["status" => "success", "id" => $statusId, "is_private" => $isPrivate === 1, "updated" => $affected > 0]);
}

// ── 9. ADMIN DELETE (Single or Bulk) ────────────────────────────────────────
if ($action === 'admin_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    status_require_admin($conn, $data);
    $idsRaw = is_array($data['ids'] ?? null) ? $data['ids'] : (isset($data['id']) ? [$data['id']] : []);
    $ids = array_values(array_unique(array_filter(array_map('intval', $idsRaw), function($n) { return $n > 0; })));
    if (empty($ids)) status_respond(400, ["status" => "error", "message" => "No valid status IDs provided."]);

    $in = implode(',', $ids);
    $deletedFiles = 0;
    $freedBytes = 0;
    $res = @$conn->query("SELECT image_file FROM gt_statuses WHERE id IN ($in)");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['image_file'])) {
                $sz = status_delete_image_file($row['image_file']);
                if ($sz > 0) {
                    $deletedFiles++;
                    $freedBytes += $sz;
                }
            }
        }
    }
    @$conn->query("DELETE FROM gt_status_views WHERE status_id IN ($in)");
    @$conn->query("DELETE FROM gt_status_likes WHERE status_id IN ($in)");
    @$conn->query("DELETE FROM gt_statuses WHERE id IN ($in)");
    status_invalidate_feed_cache();
    status_respond(200, [
        "status" => "success",
        "deleted_count" => max(0, (int)$conn->affected_rows),
        "deleted_files" => $deletedFiles,
        "freed_bytes" => $freedBytes,
    ]);
}

// ── 10B. ADMIN CREATE OFFICIAL GANATUBE STATUS (Custom duration 1h–720h) ────
if ($action === 'admin_create_official' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    status_require_admin($conn, $data);

    $mediaType = ($data['media_type'] ?? 'text') === 'image' ? 'image' : 'text';
    $textContent = status_clean_text($data['text_content'] ?? '', 280);
    if ($mediaType === 'text' && $textContent === '') {
        status_respond(400, ["status" => "error", "message" => "Please enter text for the official status."]);
    }

    $allowedFonts = ['modern', 'classic', 'typewriter', 'strong', 'script', 'pop'];
    $textFont = in_array($data['text_font'] ?? 'modern', $allowedFonts, true) ? $data['text_font'] : 'modern';

    $allowedAligns = ['left', 'center', 'right'];
    $textAlign = in_array($data['text_align'] ?? 'center', $allowedAligns, true) ? $data['text_align'] : 'center';

    $allowedStyles = ['plain', 'highlight', 'outline'];
    $textStyle = in_array($data['text_style'] ?? 'plain', $allowedStyles, true) ? $data['text_style'] : 'plain';

    $allowedColors = ['#FFFFFF', '#0A0A0A', '#F50919', '#FBBF24', '#38BDF8', '#34D399'];
    $rawColor = strtoupper(trim((string)($data['text_color'] ?? '#FFFFFF')));
    $textColor = in_array($rawColor, $allowedColors, true) ? $rawColor : '#FFFFFF';

    $allowedBgs = ['amoled', 'slate', 'crimson', 'ocean', 'emerald', 'amber', 'charcoal', 'teal'];
    $bgPreset = in_array($data['bg_preset'] ?? 'crimson', $allowedBgs, true) ? $data['bg_preset'] : 'crimson';

    // Custom duration in hours (1h .. 720h / 30 days)
    $durationHours = max(1, min(720, (int)($data['duration_hours'] ?? 24)));

    $savedImageFile = null;
    $savedImageBytes = 0;
    if ($mediaType === 'image') {
        $rawDataUrl = trim((string)($data['image_data'] ?? ''));
        if ($rawDataUrl === '' || !preg_match('/^data:image\/(webp|jpeg|jpg|png);base64,([A-Za-z0-9+\/=]+)$/i', $rawDataUrl, $m)) {
            status_respond(400, ["status" => "error", "message" => "Only JPG, PNG, or WebP images are allowed."]);
        }
        $binary = base64_decode($m[2], true);
        if ($binary === false || strlen($binary) === 0) {
            status_respond(400, ["status" => "error", "message" => "Invalid image encoding."]);
        }
        $sanitized = status_sanitize_and_validate_image($binary);
        $finalBytes = $sanitized['bytes'];
        $finalExt = $sanitized['ext'];
        if (!status_ensure_upload_dir()) {
            status_respond(500, ["status" => "error", "message" => "Could not prepare upload folder."]);
        }
        $savedImageFile = 'st_' . bin2hex(random_bytes(10)) . '.' . $finalExt;
        $savedImageBytes = strlen($finalBytes);
        if (@file_put_contents(GT_STATUS_UPLOAD_DIR . $savedImageFile, $finalBytes, LOCK_EX) === false) {
            status_respond(500, ["status" => "error", "message" => "Failed to store status image."]);
        }
    }

    $songVideoId = null;
    $songTitle = null;
    $songArtist = null;
    $songThumb = null;
    $songDuration = 0;
    $songStartSec = 0;
    $songClipSec = 15;
    if (is_array($data['song'] ?? null) && !empty($data['song']['videoId'])) {
        $vid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$data['song']['videoId']);
        if ($vid !== '' && strlen($vid) <= 32) {
            $songVideoId = $vid;
            $songTitle = status_clean_text($data['song']['title'] ?? '', 200);
            $songArtist = status_clean_text($data['song']['artist'] ?? '', 160);
            $thumb = status_clean_text($data['song']['thumbnail'] ?? '', 500);
            $songThumb = preg_match('/^https?:\/\//i', $thumb) ? $thumb : '';
            $songDuration = max(0, min(36000, (int)($data['song']['duration'] ?? 0)));
            $songClipSec = max(GT_STATUS_MIN_CLIP_SEC, min(GT_STATUS_MAX_CLIP_SEC, (int)($data['song']['clipSec'] ?? 15)));
            $maxStart = $songDuration > $songClipSec ? ($songDuration - $songClipSec) : 0;
            $songStartSec = max(0, min($maxStart > 0 ? $maxStart : 3600, (int)($data['song']['startSec'] ?? 0)));
        }
    }
    if ($mediaType === 'youtube' && !$songVideoId) {
        status_respond(400, ["status" => "error", "message" => "Please paste a valid YouTube video URL first."]);
    }

    $officialUid = 'ganatube_official';
    $officialName = status_clean_text($data['user_name'] ?? 'GanaTube', 100) ?: 'GanaTube';
    $officialAvatar = status_clean_text($data['user_avatar'] ?? 'https://ganatube.in/ganatube-logo.webp', 500);
    if (!preg_match('/^https?:\/\//i', $officialAvatar)) $officialAvatar = 'https://ganatube.in/ganatube-logo.webp';
    $officialEmail = 'official@ganatube.in';
    $textVal = $textContent !== '' ? $textContent : null;
    $isPrivate = !empty($data['is_private']) ? 1 : 0;
    $isOfficial = 1;

    $stmt = $conn->prepare(
        "INSERT INTO gt_statuses (
            user_uid, user_name, user_avatar, user_email,
            media_type, text_content, text_font, text_color, text_align, text_style, bg_preset,
            image_file, image_bytes,
            song_video_id, song_title, song_artist, song_thumbnail, song_duration, song_start_sec, song_clip_sec,
            is_private, is_official, expires_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))"
    );
    if (!$stmt) {
        if ($savedImageFile) status_delete_image_file($savedImageFile);
        status_respond(500, ["status" => "error", "message" => "Database error while creating official status."]);
    }
    $stmt->bind_param(
        "ssssssssssssissssiiiiii",
        $officialUid, $officialName, $officialAvatar, $officialEmail,
        $mediaType, $textVal, $textFont, $textColor, $textAlign, $textStyle, $bgPreset,
        $savedImageFile, $savedImageBytes,
        $songVideoId, $songTitle, $songArtist, $songThumb, $songDuration, $songStartSec, $songClipSec,
        $isPrivate, $isOfficial, $durationHours
    );
    if (!$stmt->execute()) {
        $stmt->close();
        if ($savedImageFile) status_delete_image_file($savedImageFile);
        status_respond(500, ["status" => "error", "message" => "Could not publish official status."]);
    }
    $newId = (int)$stmt->insert_id;
    $stmt->close();

    status_invalidate_feed_cache();
    $rowRes = $conn->query("SELECT * FROM gt_statuses WHERE id = $newId LIMIT 1");
    $created = $rowRes ? $rowRes->fetch_assoc() : null;
    status_respond(201, [
        "status" => "success",
        "item" => $created ? status_format_row($created, true) : null,
    ]);
}

// ── 10. ADMIN CLEANUP NOW ───────────────────────────────────────────────────
if ($action === 'admin_cleanup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    status_require_admin($conn, $data);
    $report = status_cleanup_expired($conn, true);
    status_respond(200, array_merge(["status" => "success"], $report));
}

status_respond(404, ["status" => "error", "message" => "Action not found"]);
?>
