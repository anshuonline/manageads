<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-ManageGT-Token");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$action = $_GET['action'] ?? '';
$json_input = file_get_contents('php://input');
$data = json_decode($json_input, true) ?: [];

// ── Fetch Spotify Playlist (No DB Needed - Fast & Direct) ─────────────────
if ($action === 'fetch_spotify_playlist') {
    $input = $_GET['url'] ?? ($data['url'] ?? ($_GET['id'] ?? ($data['id'] ?? '')));
    $input = trim($input);

    if (empty($input)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Please provide a Spotify playlist URL or ID"]);
        exit();
    }

    // Extract Playlist ID from URL or ID string
    $playlistId = '';
    if (preg_match('/playlist\/([a-zA-Z0-9]+)/', $input, $m)) {
        $playlistId = $m[1];
    } elseif (preg_match('/^spotify:playlist:([a-zA-Z0-9]+)$/', $input, $m)) {
        $playlistId = $m[1];
    } elseif (preg_match('/^[a-zA-Z0-9]{22}$/', $input)) {
        $playlistId = $input;
    }

    if (empty($playlistId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid Spotify playlist link or ID"]);
        exit();
    }

    $url = "https://open.spotify.com/embed/playlist/" . $playlistId;

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    $html = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || empty($html)) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "Could not reach Spotify or playlist is private/not found (HTTP $httpCode)"]);
        exit();
    }

    if (preg_match('/<script id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $m)) {
        $decoded = json_decode($m[1], true);
        $entity = $decoded['props']['pageProps']['state']['data']['entity'] ?? null;
        
        if ($entity) {
            $title = $entity['title'] ?? 'Spotify Playlist';
            
            // Pick highest resolution cover image
            $coverImage = '';
            if (!empty($entity['visualIdentity']['image']) && is_array($entity['visualIdentity']['image'])) {
                $images = $entity['visualIdentity']['image'];
                $bestImg = $images[0]['url'] ?? '';
                foreach ($images as $img) {
                    if (($img['maxWidth'] ?? 0) >= 300) {
                        $bestImg = $img['url'];
                    }
                }
                $coverImage = $bestImg;
            }

            $trackList = $entity['trackList'] ?? [];
            $tracks = [];
            foreach ($trackList as $item) {
                $trackTitle = trim($item['title'] ?? '');
                $artist = trim($item['subtitle'] ?? '');
                if (!empty($trackTitle)) {
                    $artist = str_replace("\xc2\xa0", ' ', $artist);
                    $tracks[] = [
                        'title' => $trackTitle,
                        'artist' => $artist,
                        'query' => trim($trackTitle . ' ' . $artist)
                    ];
                }
            }

            echo json_encode([
                "status" => "success",
                "id" => $playlistId,
                "title" => $title,
                "coverImage" => $coverImage,
                "total" => count($tracks),
                "tracks" => $tracks
            ]);
            exit();
        } else {
            $pageStatus = $decoded['props']['pageProps']['status'] ?? 'unknown';
            echo json_encode(["status" => "error", "message" => "Spotify playlist not found or private (Status: $pageStatus)"]);
            exit();
        }
    }

    echo json_encode(["status" => "error", "message" => "Could not parse Spotify playlist data"]);
    exit();
}

require_once 'config.php';

// Set Indian Timezone globally for PHP and MySQL
date_default_timezone_set('Asia/Kolkata');
$conn->query("SET time_zone = '+05:30'");

// ── ManageGT Signed Admin Token Helpers (HMAC-SHA256) ────────────────────────
function manageGtSigningSecret(): string {
    global $db_host, $db_user, $db_pass, $db_name;
    return hash('sha256', 'gt_managegt_hmac_v1|' . ($db_host ?? '') . '|' . ($db_user ?? '') . '|' . ($db_pass ?? '') . '|' . ($db_name ?? ''), true);
}

function manageGtBase64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function manageGtBase64UrlDecode(string $data): string {
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    return base64_decode(strtr($data, '-_', '+/')) ?: '';
}

function issueManageGtToken(int $adminId, string $username): string {
    $now = time();
    $payload = manageGtBase64UrlEncode(json_encode([
        'uid' => $adminId,
        'u'   => $username,
        'iat' => $now,
        'exp' => $now + (7 * 86400),
    ]));
    $sig = manageGtBase64UrlEncode(hash_hmac('sha256', $payload, manageGtSigningSecret(), true));
    return 'gtm1.' . $payload . '.' . $sig;
}

function getManageGtRequestToken(): ?string {
    $token = $_SERVER['HTTP_X_MANAGEGT_TOKEN'] ?? '';
    if (!$token && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'x-managegt-token' && trim($v) !== '') {
                $token = trim($v);
                break;
            }
        }
    }
    if (!$token) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!$auth && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strtolower($k) === 'authorization') {
                    $auth = $v;
                    break;
                }
            }
        }
        if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $auth, $m)) {
            $token = trim($m[1]);
        }
    }
    return $token !== '' ? $token : null;
}

function requireManageGtAdmin(): array {
    global $conn;
    $token = getManageGtRequestToken();
    if (!$token || substr_count($token, '.') !== 2) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized: Admin login required"]);
        exit();
    }
    [$prefix, $payloadB64, $sigB64] = explode('.', $token, 3);
    if ($prefix !== 'gtm1') {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized: Invalid token version — please log in again"]);
        exit();
    }
    $expectedSig = manageGtBase64UrlEncode(hash_hmac('sha256', $payloadB64, manageGtSigningSecret(), true));
    if (!hash_equals($expectedSig, $sigB64)) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized: Invalid admin token"]);
        exit();
    }
    $payload = json_decode(manageGtBase64UrlDecode($payloadB64), true);
    if (!is_array($payload) || empty($payload['u']) || empty($payload['exp']) || time() > (int)$payload['exp']) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized: Admin session expired — please log in again"]);
        exit();
    }
    $uEsc = $conn->real_escape_string((string)$payload['u']);
    $chk = $conn->query("SELECT id, username FROM admins WHERE username = '$uEsc' LIMIT 1");
    if (!$chk || $chk->num_rows !== 1) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized: Admin account not found"]);
        exit();
    }
    return $payload;
}

if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    
    $username = $conn->real_escape_string($data['username'] ?? '');
    $password = $data['password'] ?? '';
    
    $res = $conn->query("SELECT * FROM admins WHERE username = '$username'");
    if ($res && $res->num_rows === 1) {
        $row = $res->fetch_assoc();
        if (md5($password) === $row['password']) {
            $signedToken = issueManageGtToken((int)($row['id'] ?? 1), (string)$row['username']);
            echo json_encode(["status" => "success", "token" => $signedToken]);
            exit();
        }
    }
    http_response_code(401);
    echo json_encode(["status" => "error", "message" => "Invalid credentials"]);
    exit();
}

// ── Combined App Init (Performance: 4 queries in 1 request) ────────────────
if ($action === 'app_init') {
    header("Cache-Control: public, max-age=600, s-maxage=1800, stale-while-revalidate=3600");
    $result = [];
    // Sections
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_sections'");
    $result['sections'] = ($res && $res->num_rows > 0) ? json_decode($res->fetch_assoc()['setting_value'], true) : new stdClass();
    // Playlists
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_playlists'");
    $result['playlists'] = ($res && $res->num_rows > 0) ? json_decode($res->fetch_assoc()['setting_value'], true) : new stdClass();
    // Header
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_header'");
    $result['header'] = ($res && $res->num_rows > 0) ? json_decode($res->fetch_assoc()['setting_value'], true) : new stdClass();
    // Popups
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_popups'");
    $result['popups'] = ($res && $res->num_rows > 0) ? json_decode($res->fetch_assoc()['setting_value'], true) : new stdClass();
    // Blocked Content
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'blocked_content'");
    $result['blocked_content'] = ($res && $res->num_rows > 0) ? json_decode($res->fetch_assoc()['setting_value'], true) : [];

    echo json_encode($result);
    $conn->close();
    exit();
}

// ── Sections ────────────────────────────────────────────────────────────────

if ($action === 'get_sections') {
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_sections'");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        echo $row['setting_value'];
    } else {
        echo json_encode(new stdClass());
    }
    exit();
}

if ($action === 'save_sections' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['sectionsData'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload"]);
        exit();
    }
    $json_data = $conn->real_escape_string(json_encode($data['sectionsData']));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('custom_sections', '$json_data') 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Sections updated successfully!"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database error"]);
    }
    exit();
}



if ($action === 'get_discovery') {
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'discovery_songs'");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        echo $row['setting_value'];
    } else {
        echo json_encode([]);
    }
    exit();
}

if ($action === 'save_discovery' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['discoveryData'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload"]);
        exit();
    }
    $json_data = $conn->real_escape_string(json_encode($data['discoveryData']));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('discovery_songs', '$json_data') 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Discovery songs updated!"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to write discovery songs to database."]);
    }
    exit();
}

if ($action === 'submit_feedback' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rating = (int)($data['rating'] ?? 0);
    $suggestion = $conn->real_escape_string($data['suggestion'] ?? '');
    $user_name = $conn->real_escape_string($data['user_name'] ?? 'Guest');

    // Get IP
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $ip = explode(',', $ip)[0];
    
    // Fetch Location
    $location = 'Unknown';
    if ($ip && $ip !== '::1' && $ip !== '127.0.0.1') {
        $ch = curl_init("http://ip-api.com/json/" . trim($ip));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        $res = curl_exec($ch);
        curl_close($ch);
        if ($res) {
            $geo = json_decode($res, true);
            if ($geo && isset($geo['status']) && $geo['status'] === 'success') {
                $location = $geo['city'] . ', ' . $geo['regionName'] . ', ' . $geo['country'];
            }
        }
    }
    
    $location = $conn->real_escape_string($location);

    $sql = "INSERT INTO user_feedback (rating, suggestion, user_name, location) VALUES ($rating, '$suggestion', '$user_name', '$location')";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Feedback saved successfully"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to save feedback", "sql_error" => $conn->error]);
    }
    exit();
}

// ── Submit Feature Request ───────────────────────────────────────────────────
if ($action === 'submit_feature_request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($conn->real_escape_string($data['title'] ?? ''));
    $description = trim($conn->real_escape_string($data['description'] ?? ''));
    $category = trim($conn->real_escape_string($data['category'] ?? 'General'));
    $user_name = trim($conn->real_escape_string($data['user_name'] ?? 'Guest'));
    $user_email = trim($conn->real_escape_string($data['user_email'] ?? ''));

    if (empty($title) || empty($description)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Feature title and description are required"]);
        exit();
    }

    // Get IP
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $ip = explode(',', $ip)[0];
    
    // Fetch Location
    $location = 'Unknown';
    if ($ip && $ip !== '::1' && $ip !== '127.0.0.1') {
        $ch = curl_init("http://ip-api.com/json/" . trim($ip));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        $res = curl_exec($ch);
        curl_close($ch);
        if ($res) {
            $geo = json_decode($res, true);
            if ($geo && isset($geo['status']) && $geo['status'] === 'success') {
                $location = $geo['city'] . ', ' . $geo['regionName'] . ', ' . $geo['country'];
            }
        }
    }
    
    $location = $conn->real_escape_string($location);

    $sql = "INSERT INTO feature_requests (title, description, category, user_name, user_email, ip_address, location) 
            VALUES ('$title', '$description', '$category', '$user_name', '$user_email', '$ip', '$location')";
    
    if ($conn->query($sql) === TRUE) {
        echo json_encode([
            "status" => "success", 
            "message" => "Feature request submitted successfully",
            "id" => $conn->insert_id
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            "status" => "error", 
            "message" => "Failed to save feature request", 
            "sql_error" => $conn->error
        ]);
    }
    exit();
}

// ── Playlists ────────────────────────────────────────────────────────────────

if ($action === 'get_playlists') {
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_playlists'");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        echo $row['setting_value'];
    } else {
        echo json_encode(new stdClass());
    }
    exit();
}

if ($action === 'save_playlists' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['playlistsData'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload — missing playlistsData"]);
        exit();
    }
    $json_data = $conn->real_escape_string(json_encode($data['playlistsData']));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('custom_playlists', '$json_data') 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Playlists saved successfully!"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to write playlists to database."]);
    }
    exit();
}

// ── Header ────────────────────────────────────────────────────────────────────

if ($action === 'get_header') {
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_header'");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        echo $row['setting_value'];
    } else {
        echo json_encode(new stdClass());
    }
    exit();
}

if ($action === 'save_header' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['headerData'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload — missing headerData"]);
        exit();
    }
    $json_data = $conn->real_escape_string(json_encode($data['headerData']));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('custom_header', '$json_data') 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Header saved successfully!"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to write header to database."]);
    }
    exit();
}

// ── Custom Popups ─────────────────────────────────────────────────────────────

if ($action === 'get_popups') {
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_popups'");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        echo $row['setting_value'];
    } else {
        echo json_encode(new stdClass());
    }
    exit();
}

if ($action === 'save_popups' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['popupsData'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload — missing popupsData"]);
        exit();
    }
    $json_data = $conn->real_escape_string(json_encode($data['popupsData']));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('custom_popups', '$json_data') 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Popups saved successfully!"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to write popups to database."]);
    }
    exit();
}

// ── Blocked Content / Filter ──────────────────────────────────────────────────

if ($action === 'get_blocked_content') {
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'blocked_content'");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        echo $row['setting_value'] ?: json_encode([]);
    } else {
        echo json_encode([]);
    }
    exit();
}

if ($action === 'save_blocked_content' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['blockedContent'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload — missing blockedContent"]);
        exit();
    }
    $json_data = $conn->real_escape_string(json_encode($data['blockedContent']));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('blocked_content', '$json_data') 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Blocked content saved successfully!"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to write blocked content to database."]);
    }
    exit();
}

// ── Home Feed Announcements ──────────────────────────────────────────────────

if ($action === 'get_announcements') {
    header("Cache-Control: public, max-age=60");
    $res = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'home_announcements' LIMIT 1");
    if ($res && $res->num_rows > 0) {
        $row = $res->fetch_assoc();
        $decoded = json_decode($row['setting_value'] ?: '[]', true);
        if (!is_array($decoded)) $decoded = [];
        echo json_encode(["status" => "success", "announcements" => $decoded]);
    } else {
        echo json_encode(["status" => "success", "announcements" => []]);
    }
    exit();
}

if ($action === 'save_announcements' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($data['announcements']) || !is_array($data['announcements'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload — missing announcements array"]);
        exit();
    }
    $clean = [];
    foreach ($data['announcements'] as $item) {
        if (!is_array($item)) continue;
        $title = trim(strval($item['title'] ?? ''));
        $message = trim(strval($item['message'] ?? ''));
        if ($title === '' && $message === '') continue;
        $allowedTypes = ['update', 'feature', 'event', 'maintenance', 'notice'];
        $type = strtolower(trim(strval($item['type'] ?? 'update')));
        if (!in_array($type, $allowedTypes, true)) $type = 'update';
        $linkUrl = trim(strval($item['linkUrl'] ?? ''));
        if ($linkUrl !== '' && !preg_match('/^(\/|https?:\/\/)/i', $linkUrl)) {
            $linkUrl = '';
        }
        $clean[] = [
            'id'        => trim(strval($item['id'] ?? uniqid('ann_'))),
            'title'     => mb_substr($title, 0, 140),
            'message'   => mb_substr($message, 0, 600),
            'type'      => $type,
            'sender'    => mb_substr(trim(strval($item['sender'] ?? 'Team GanaTube')) ?: 'Team GanaTube', 0, 60),
            'linkLabel' => mb_substr(trim(strval($item['linkLabel'] ?? '')), 0, 40),
            'linkUrl'   => mb_substr($linkUrl, 0, 300),
            'isActive'  => !empty($item['isActive']),
            'isPinned'  => !empty($item['isPinned']),
            'createdAt' => trim(strval($item['createdAt'] ?? date('c'))),
            'updatedAt' => date('c'),
        ];
    }
    $json_data = $conn->real_escape_string(json_encode(array_values($clean), JSON_UNESCAPED_UNICODE));
    $sql = "INSERT INTO app_settings (setting_key, setting_value) VALUES ('home_announcements', '$json_data')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
    if ($conn->query($sql) === TRUE) {
        echo json_encode([
            "status" => "success",
            "message" => "Announcements saved successfully!",
            "announcements" => array_values($clean),
        ]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Failed to save announcements to database."]);
    }
    exit();
}

// ── Image Upload ──────────────────────────────────────────────────────────────

if ($action === 'upload_image' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireManageGtAdmin();
    if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "No image uploaded or upload error"]);
        exit();
    }

    $upload_dir = __DIR__ . '/uploads/';
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0777, true);
    }

    $tmp_name = $_FILES['image']['tmp_name'];
    $file_info = getimagesize($tmp_name);
    if (!$file_info) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid image file."]);
        exit();
    }

    $mime = $file_info['mime'];
    $width = $file_info[0];
    $height = $file_info[1];

    // Create GD resource
    $image = null;
    switch ($mime) {
        case 'image/jpeg': $image = imagecreatefromjpeg($tmp_name); break;
        case 'image/png':  $image = imagecreatefrompng($tmp_name); break;
        case 'image/webp': $image = imagecreatefromwebp($tmp_name); break;
        case 'image/gif':  $image = imagecreatefromgif($tmp_name); break;
    }

    if (!$image) {
        $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
        $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (!in_array($ext, $allowedExt, true)) {
            http_response_code(400);
            echo json_encode(["status" => "error", "message" => "Unsupported image extension."]);
            exit();
        }
        $new_filename = uniqid('img_') . '.' . $ext;
        $target_path = $upload_dir . $new_filename;
        move_uploaded_file($tmp_name, $target_path);
    } else {
        // Optimization: Resize if width > 1200
        $max_width = 1200;
        if ($width > $max_width) {
            $ratio = $max_width / $width;
            $new_width = $max_width;
            $new_height = intval($height * $ratio);

            $new_image = imagecreatetruecolor($new_width, $new_height);
            // Handle transparency
            imagealphablending($new_image, false);
            imagesavealpha($new_image, true);
            $transparent = imagecolorallocatealpha($new_image, 255, 255, 255, 127);
            imagefilledrectangle($new_image, 0, 0, $new_width, $new_height, $transparent);

            imagecopyresampled($new_image, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
            imagedestroy($image);
            $image = $new_image;
        } else {
            // Even if not resized, handle transparency for conversion
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        // Always save as WebP for best compression
        $new_filename = uniqid('img_opt_') . '.webp';
        $target_path = $upload_dir . $new_filename;
        
        // 80 is the quality out of 100
        imagewebp($image, $target_path, 80);
        imagedestroy($image);
    }

    // Return absolute URL assuming manageads.ganatube.in
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'];
    $url = $protocol . $host . '/uploads/' . $new_filename;
    
    echo json_encode(["status" => "success", "imageUrl" => $url]);
    exit();
}

http_response_code(404);
echo json_encode(["status" => "error", "message" => "Action not found"]);
?>
