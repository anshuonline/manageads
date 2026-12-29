<?php
// Enable CORS for Angular App
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

// Handle Preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once 'config.php';
require_once 'mailer.php';
require_once 'firebase_auth.php';

// Ensure welcome_email_sent column exists
$col_check = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'welcome_email_sent'");
if ($col_check && $col_check->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN welcome_email_sent TINYINT(1) DEFAULT 0");
}

// Ensure total_plays column exists
$col_check_plays = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'total_plays'");
if ($col_check_plays && $col_check_plays->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN total_plays INT UNSIGNED DEFAULT 0");
}

// Ensure photo_url column exists
$col_check_photo = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'photo_url'");
if ($col_check_photo && $col_check_photo->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN photo_url VARCHAR(500) DEFAULT NULL");
}

// Ensure hide_profile_pic & custom_avatar_url columns exist (global avatar prefs)
$col_check_hide_pic = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'hide_profile_pic'");
if ($col_check_hide_pic && $col_check_hide_pic->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN hide_profile_pic TINYINT(1) NOT NULL DEFAULT 0");
}
$col_check_custom_av = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'custom_avatar_url'");
if ($col_check_custom_av && $col_check_custom_av->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN custom_avatar_url VARCHAR(500) DEFAULT NULL");
}

// Ensure password_hash, security_question, security_answer_hash columns exist
$col_check_pw = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'password_hash'");
if ($col_check_pw && $col_check_pw->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN password_hash VARCHAR(64) DEFAULT NULL, ADD COLUMN security_question VARCHAR(255) DEFAULT NULL, ADD COLUMN security_answer_hash VARCHAR(64) DEFAULT NULL");
}

// Ensure closed account columns exist on user_profiles
$col_check_closed = $conn->query("SHOW COLUMNS FROM user_profiles LIKE 'is_closed'");
if ($col_check_closed && $col_check_closed->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles
        ADD COLUMN is_closed TINYINT(1) DEFAULT 0,
        ADD COLUMN closed_at DATETIME DEFAULT NULL,
        ADD COLUMN reactivate_until DATETIME DEFAULT NULL,
        ADD COLUMN close_reason VARCHAR(255) DEFAULT NULL,
        ADD COLUMN close_reason_other TEXT DEFAULT NULL");
}

// Ensure dedicated closed_accounts audit/tracking table exists
@$conn->query("CREATE TABLE IF NOT EXISTS closed_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    display_name VARCHAR(255) DEFAULT NULL,
    reason VARCHAR(255) DEFAULT NULL,
    reason_other TEXT DEFAULT NULL,
    closed_at DATETIME NOT NULL,
    reactivate_until DATETIME NOT NULL,
    status ENUM('closed', 'reactivated', 'expired') NOT NULL DEFAULT 'closed',
    reactivated_at DATETIME DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_closed_email (email),
    INDEX idx_closed_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'email_register') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $emailRaw = strtolower(trim($input['email'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $name = trim($input['name'] ?? '');
    $question = trim($input['security_question'] ?? '');
    $answer = strtolower(trim((string)($input['security_answer'] ?? '')));

    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Please enter a valid email address.']);
        exit;
    }
    if (strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Password must be at least 6 characters.']);
        exit;
    }
    if (empty($question) || empty($answer)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Please select a security question and enter an answer.']);
        exit;
    }

    $email = $conn->real_escape_string($emailRaw);
    $pwHash = md5($password);
    $ansHash = md5($answer);
    $qEsc = $conn->real_escape_string($question);
    $nameEsc = $conn->real_escape_string($name ?: explode('@', $emailRaw)[0]);

    $exists = $conn->query("SELECT email, password_hash FROM user_profiles WHERE email = '$email' LIMIT 1");
    if ($exists && $exists->num_rows > 0) {
        $row = $exists->fetch_assoc();
        if (!empty($row['password_hash'])) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'message' => 'An account with this email already exists. Please sign in.']);
            exit;
        }
        $conn->query("UPDATE user_profiles SET password_hash = '$pwHash', security_question = '$qEsc', security_answer_hash = '$ansHash', display_name = IF(display_name = '' OR display_name IS NULL, '$nameEsc', display_name) WHERE email = '$email'");
    } else {
        $conn->query("INSERT INTO user_profiles (email, display_name, password_hash, security_question, security_answer_hash, preferred_languages, liked_songs, recent_plays, listening_preferences) VALUES ('$email', '$nameEsc', '$pwHash', '$qEsc', '$ansHash', '[]', '[]', '[]', '{}')");
    }

    echo json_encode([
        'status' => 'success',
        'user' => [
            'email' => $emailRaw,
            'displayName' => $name ?: explode('@', $emailRaw)[0],
            'photoURL' => '',
            'hasPassword' => true,
            'hasSecurityQuestion' => true,
            'passwordHash' => $pwHash
        ]
    ]);
    exit;
}

if ($action === 'email_login') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $emailRaw = strtolower(trim($input['email'] ?? ''));
    $password = (string)($input['password'] ?? '');

    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) || empty($password)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Email and password are required.']);
        exit;
    }

    $email = $conn->real_escape_string($emailRaw);
    $res = $conn->query("SELECT email, display_name, photo_url, password_hash, security_question, is_closed, closed_at, reactivate_until, close_reason FROM user_profiles WHERE email = '$email' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'No account found with this email.']);
        exit;
    }

    $row = $res->fetch_assoc();
    if (empty($row['password_hash'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'This account uses Google Sign-In. Sign in with Google and set a password in Profile.']);
        exit;
    }

    if (md5($password) !== $row['password_hash']) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Incorrect password.']);
        exit;
    }

    // Check if account is closed
    if (!empty($row['is_closed']) && (int)$row['is_closed'] === 1) {
        $now = time();
        $untilTs = !empty($row['reactivate_until']) ? strtotime($row['reactivate_until']) : 0;
        $daysLeft = $untilTs > $now ? (int)ceil(($untilTs - $now) / 86400) : 0;
        $expired = ($untilTs > 0 && $now > $untilTs);

        if ($expired) {
            $conn->query("UPDATE closed_accounts SET status = 'expired' WHERE email = '$email' AND status = 'closed'");
        }

        echo json_encode([
            'status' => 'account_closed',
            'code' => 'account_closed',
            'expired' => $expired,
            'closed_at' => $row['closed_at'],
            'reactivate_until' => $row['reactivate_until'],
            'days_remaining' => $daysLeft,
            'reason' => $row['close_reason'] ?: '',
            'message' => $expired
                ? 'Your account was permanently closed and the 60-day reactivation period has expired.'
                : 'You closed your account. Do you want to reactivate it?',
            'user' => [
                'email' => $row['email'],
                'displayName' => $row['display_name'] ?: explode('@', $emailRaw)[0],
                'photoURL' => $row['photo_url'] ?: '',
                'hasPassword' => true,
                'hasSecurityQuestion' => !empty($row['security_question']),
                'passwordHash' => $row['password_hash']
            ]
        ]);
        exit;
    }

    echo json_encode([
        'status' => 'success',
        'user' => [
            'email' => $row['email'],
            'displayName' => $row['display_name'] ?: explode('@', $emailRaw)[0],
            'photoURL' => $row['photo_url'] ?: '',
            'hasPassword' => true,
            'hasSecurityQuestion' => !empty($row['security_question']),
            'passwordHash' => $row['password_hash']
        ]
    ]);
    exit;
}

if ($action === 'set_password_security') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $emailRaw = '';
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $authHdr = $headers['Authorization'] ?? ($headers['authorization'] ?? '');
    if (!empty($authHdr)) {
        $fbUser = gtRequireFirebaseUser();
        $emailRaw = strtolower(trim($fbUser['email']));
    } else {
        $emailRaw = strtolower(trim($input['email'] ?? ''));
    }

    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Valid email required.']);
        exit;
    }

    $email = $conn->real_escape_string($emailRaw);
    $password = (string)($input['password'] ?? '');
    $question = trim($input['security_question'] ?? '');
    $answer = strtolower(trim((string)($input['security_answer'] ?? '')));

    $updates = [];
    if (!empty($password)) {
        if (strlen($password) < 6) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Password must be at least 6 characters.']);
            exit;
        }
        $updates[] = "password_hash = '" . md5($password) . "'";
    }
    if (!empty($question) && !empty($answer)) {
        $updates[] = "security_question = '" . $conn->real_escape_string($question) . "'";
        $updates[] = "security_answer_hash = '" . md5($answer) . "'";
    }

    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Provide a password or security question & answer.']);
        exit;
    }

    $exists = $conn->query("SELECT email FROM user_profiles WHERE email = '$email' LIMIT 1");
    if (!$exists || $exists->num_rows === 0) {
        $conn->query("INSERT INTO user_profiles (email, preferred_languages, liked_songs, recent_plays, listening_preferences) VALUES ('$email', '[]', '[]', '[]', '{}')");
    }
    $conn->query("UPDATE user_profiles SET " . implode(', ', $updates) . " WHERE email = '$email'");
    echo json_encode(['status' => 'success']);
    exit;
}

if ($action === 'get_security_question') {
    $emailRaw = strtolower(trim($_GET['email'] ?? ''));
    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Enter a valid email address.']);
        exit;
    }
    $email = $conn->real_escape_string($emailRaw);
    $res = $conn->query("SELECT security_question FROM user_profiles WHERE email = '$email' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'No account found with this email.']);
        exit;
    }
    $row = $res->fetch_assoc();
    if (empty($row['security_question'])) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'No security question set for this account. Please sign in with Google.']);
        exit;
    }
    echo json_encode(['status' => 'success', 'security_question' => $row['security_question']]);
    exit;
}

if ($action === 'reset_password') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $emailRaw = strtolower(trim($input['email'] ?? ''));
    $answer = strtolower(trim((string)($input['security_answer'] ?? '')));
    $newPassword = (string)($input['new_password'] ?? '');

    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) || empty($answer) || strlen($newPassword) < 6) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Valid email, security answer, and password (min 6 chars) required.']);
        exit;
    }

    $email = $conn->real_escape_string($emailRaw);
    $res = $conn->query("SELECT security_answer_hash FROM user_profiles WHERE email = '$email' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Account not found.']);
        exit;
    }
    $row = $res->fetch_assoc();
    if (empty($row['security_answer_hash']) || md5($answer) !== $row['security_answer_hash']) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Incorrect security answer.']);
        exit;
    }

    $newHash = md5($newPassword);
    $conn->query("UPDATE user_profiles SET password_hash = '$newHash' WHERE email = '$email'");
    echo json_encode(['status' => 'success', 'message' => 'Password updated! You can now sign in.']);
    exit;
}

if ($action === 'getProfile') {
    $fbUser = gtRequireAuthUser($conn);
    $email = $conn->real_escape_string($fbUser['email']);
    $name = isset($_GET['name']) ? $conn->real_escape_string(trim($_GET['name'])) : $conn->real_escape_string($fbUser['name']);
    $photo = isset($_GET['photo']) ? $conn->real_escape_string(trim($_GET['photo'])) : $conn->real_escape_string($fbUser['picture']);

    $sql = "SELECT display_name, photo_url, COALESCE(hide_profile_pic, 0) AS hide_profile_pic, custom_avatar_url, preferred_languages, liked_songs, recent_plays, listening_preferences, welcome_email_sent, total_plays, CASE WHEN password_hash IS NOT NULL AND password_hash != '' THEN 1 ELSE 0 END AS has_password FROM user_profiles WHERE email = '$email'";
    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        
        // Update photo_url if a fresh one is provided
        if (!empty($photo) && (empty($row['photo_url']) || $row['photo_url'] !== $photo)) {
            $conn->query("UPDATE user_profiles SET photo_url = '$photo' WHERE email = '$email'");
            $row['photo_url'] = $photo;
        }

        // Update display_name if DB currently has empty name and a fresh name is provided
        if (!empty($name) && empty($row['display_name'])) {
            $conn->query("UPDATE user_profiles SET display_name = '$name' WHERE email = '$email'");
            $row['display_name'] = $name;
        }

        // If user never received the welcome email (e.g. first-time login), send it!
        if (empty($row['welcome_email_sent']) || (int)$row['welcome_email_sent'] === 0) {
            $displayName = !empty($name) ? $name : (!empty($row['display_name']) ? $row['display_name'] : '');
            try {
                GanaTubeMailer::sendWelcomeEmail($email, $displayName);
            } catch (Throwable $e) {}
            $conn->query("UPDATE user_profiles SET welcome_email_sent = 1 WHERE email = '$email'");
        }

        $recentPlays = json_decode($row['recent_plays']);
        $recentCount = is_array($recentPlays) ? count($recentPlays) : 0;
        if (is_array($recentPlays) && $recentCount > 100) {
            $recentPlays = array_slice($recentPlays, 0, 100);
        }

        $totalPlays = isset($row['total_plays']) ? (int)$row['total_plays'] : 0;
        if ($totalPlays < $recentCount) {
            $totalPlays = $recentCount;
            @$conn->query("UPDATE user_profiles SET total_plays = $totalPlays WHERE email = '$email'");
        }

        $hasPassword = ((int)($row['has_password'] ?? 0) === 1);

        echo json_encode([
            "status" => "success",
            "display_name" => $row['display_name'],
            "photo_url" => $row['photo_url'] ?? null,
            "hide_profile_pic" => ((int)($row['hide_profile_pic'] ?? 0) === 1),
            "custom_avatar_url" => (!empty($row['custom_avatar_url']) ? $row['custom_avatar_url'] : null),
            "preferred_languages" => json_decode($row['preferred_languages']),
            "liked_songs" => json_decode($row['liked_songs']),
            "recent_plays" => $recentPlays,
            "listening_preferences" => json_decode($row['listening_preferences']),
            "total_plays" => $totalPlays,
            "has_password" => $hasPassword,
            "hasPassword" => $hasPassword
        ]);
    } else {
        // Auto-create user in DB on first-time signup
        $cleanName = !empty($name) ? "'$name'" : "NULL";
        $cleanPhoto = !empty($photo) ? "'$photo'" : "NULL";
        $insert_sql = "INSERT INTO user_profiles (email, display_name, photo_url, welcome_email_sent) VALUES ('$email', $cleanName, $cleanPhoto, 1) ON DUPLICATE KEY UPDATE welcome_email_sent = 1, photo_url = COALESCE(VALUES(photo_url), photo_url)";
        $conn->query($insert_sql);
        
        // Dispatch beautiful Hostinger SMTP welcome email
        try {
            GanaTubeMailer::sendWelcomeEmail($email, $name);
        } catch (Throwable $e) {}
        
        echo json_encode([
            "status" => "success",
            "message" => "User created, welcome email sent, returning defaults.",
            "display_name" => !empty($name) ? $name : null,
            "photo_url" => !empty($photo) ? $photo : null,
            "preferred_languages" => null,
            "liked_songs" => null,
            "recent_plays" => null,
            "listening_preferences" => null
        ]);
    }
} 
elseif ($action === 'updateAvatarPrivacy') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true) ?: [];
    $emailRaw = strtolower(trim($fbUser['email']));
    $email = $conn->real_escape_string($emailRaw);

    $hasHide = array_key_exists('hide_profile_pic', $data);
    $hasCustom = array_key_exists('custom_avatar_url', $data);

    $conn->query("INSERT INTO user_profiles (email, hide_profile_pic, preferred_languages, liked_songs, recent_plays, listening_preferences)
                  VALUES ('$email', 0, '[]', '[]', '[]', '{}')
                  ON DUPLICATE KEY UPDATE email = VALUES(email)");

    $sets = [];
    if ($hasHide) {
        $hideVal = !empty($data['hide_profile_pic']) ? 1 : 0;
        $sets[] = "hide_profile_pic = $hideVal";
    }
    if ($hasCustom) {
        $rawCustom = trim((string)($data['custom_avatar_url'] ?? ''));
        if ($rawCustom === '') {
            $sets[] = "custom_avatar_url = NULL";
        } elseif (strlen($rawCustom) <= 500 && preg_match('/^https?:\/\/[^\s"\'<>()\\\\]+$/i', $rawCustom) === 1) {
            $escCustom = $conn->real_escape_string($rawCustom);
            $sets[] = "custom_avatar_url = '$escCustom'";
        } else {
            http_response_code(400);
            echo json_encode(["status" => "error", "message" => "Invalid avatar URL. Use an http:// or https:// image link."]);
            exit;
        }
    }
    if (!empty($sets)) {
        $conn->query("UPDATE user_profiles SET " . implode(', ', $sets) . " WHERE LOWER(email) = '$email'");
    }

    $curRes = $conn->query("SELECT COALESCE(hide_profile_pic, 0) AS hide_profile_pic, custom_avatar_url, photo_url FROM user_profiles WHERE LOWER(email) = '$email' LIMIT 1");
    $curRow = $curRes ? $curRes->fetch_assoc() : null;
    $isHidden = $curRow && ((int)($curRow['hide_profile_pic'] ?? 0) === 1);
    $curCustom = ($curRow && !empty($curRow['custom_avatar_url'])) ? (string)$curRow['custom_avatar_url'] : null;
    $curPhoto = ($curRow && !empty($curRow['photo_url'])) ? (string)$curRow['photo_url'] : null;

    if ($isHidden) {
        @$conn->query("UPDATE gt_chat_messages SET user_avatar = NULL WHERE LOWER(TRIM(user_email)) = '$email'");
    } else {
        $effectiveAvatar = $curCustom ?: $curPhoto;
        if ($effectiveAvatar !== null && $effectiveAvatar !== '') {
            $escEff = $conn->real_escape_string($effectiveAvatar);
            @$conn->query("UPDATE gt_chat_messages SET user_avatar = '$escEff' WHERE LOWER(TRIM(user_email)) = '$email'");
        } else {
            @$conn->query("UPDATE gt_chat_messages SET user_avatar = NULL WHERE LOWER(TRIM(user_email)) = '$email'");
        }
    }

    echo json_encode([
        "status" => "success",
        "hide_profile_pic" => $isHidden,
        "custom_avatar_url" => $curCustom,
    ]);
    exit;
}
elseif ($action === 'updateProfile') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true);
    $email = $conn->real_escape_string($fbUser['email']);

    $preferred_languages = isset($data['preferred_languages']) ? $conn->real_escape_string(json_encode($data['preferred_languages'])) : '[]';
    $liked_songs = isset($data['liked_songs']) ? $conn->real_escape_string(json_encode($data['liked_songs'])) : '[]';
    
    // Server-side safeguard: Cap recent plays to 100 to prevent database bloat and PHP memory exhaustion
    $recent_plays_array = isset($data['recent_plays']) && is_array($data['recent_plays']) ? $data['recent_plays'] : [];
    if (count($recent_plays_array) > 100) {
        $recent_plays_array = array_slice($recent_plays_array, 0, 100);
    }
    $recent_plays = $conn->real_escape_string(json_encode($recent_plays_array));
    
    $listening_preferences = isset($data['listening_preferences']) ? $conn->real_escape_string(json_encode($data['listening_preferences'])) : '[]';

    $increment_play = isset($data['increment_play']) && $data['increment_play'] ? true : false;
    $total_plays_input = isset($data['total_plays']) ? (int)$data['total_plays'] : 0;

    $play_update = "";
    if ($increment_play) {
        $play_update = ", total_plays = GREATEST(COALESCE(total_plays, 0) + 1, $total_plays_input)";
    } elseif ($total_plays_input > 0) {
        $play_update = ", total_plays = GREATEST(COALESCE(total_plays, 0), $total_plays_input)";
    }

    $initial_plays = $increment_play ? max(1, $total_plays_input) : $total_plays_input;

    $sql = "INSERT INTO user_profiles (email, preferred_languages, liked_songs, recent_plays, listening_preferences, total_plays) 
            VALUES ('$email', '$preferred_languages', '$liked_songs', '$recent_plays', '$listening_preferences', $initial_plays)
            ON DUPLICATE KEY UPDATE 
            preferred_languages = VALUES(preferred_languages), 
            liked_songs = VALUES(liked_songs), 
            recent_plays = VALUES(recent_plays),
            listening_preferences = VALUES(listening_preferences)" . $play_update;

    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Profile updated successfully"]);
    } else {
        echo json_encode(["status" => "error", "message" => "Error updating profile: " . $conn->error]);
    }
} 
elseif ($action === 'recordPlay') {
    $fbUser = gtRequireFirebaseUser();
    $email = $conn->real_escape_string($fbUser['email']);
    $conn->query("UPDATE user_profiles SET total_plays = GREATEST(COALESCE(total_plays, 0) + 1, 1) WHERE email = '$email'");
    echo json_encode(["status" => "success"]);
    exit;
} 
elseif ($action === 'updateUsername') {
    $fbUser = gtRequireFirebaseUser();
    $data = json_decode(file_get_contents("php://input"), true);
    $email = $conn->real_escape_string($fbUser['email']);
    $raw_name = isset($data['display_name']) ? trim((string)$data['display_name']) : '';
    $display_name = $raw_name;
    $auto = !empty($data['auto']);
    
    if (empty($raw_name)) {
        echo json_encode(["status" => "error", "message" => "display_name is required"]);
        exit;
    }

    $base_name = $raw_name;
    $success = false;
    $attempts = 0;
    
    while (!$success && $attempts < 10) {
        $attempts++;
        $esc_name = $conn->real_escape_string($display_name);

        // Explicit case-insensitive availability check first (prevents hang in non-exception mysqli mode)
        $chk = $conn->query("SELECT email FROM user_profiles WHERE LOWER(display_name) = LOWER('$esc_name') AND LOWER(email) != LOWER('$email') LIMIT 1");
        if ($chk && $chk->num_rows > 0) {
            if ($auto) {
                $display_name = $base_name . '-' . mt_rand(100, 9999);
                continue;
            } else {
                echo json_encode(["status" => "error", "code" => "username_taken", "message" => "Username is already taken. Please try another one."]);
                exit;
            }
        }

        $sql = "INSERT INTO user_profiles (email, display_name) VALUES ('$email', '$esc_name')
                ON DUPLICATE KEY UPDATE display_name = VALUES(display_name)";

        try {
            $res = $conn->query($sql);
            if ($res === TRUE) {
                $success = true;
                echo json_encode(["status" => "success", "message" => "Username updated in DB", "display_name" => $display_name]);
                exit;
            } else {
                if ($conn->errno == 1062 || (strpos((string)$conn->error, 'Duplicate entry') !== false)) {
                    if ($auto) {
                        $display_name = $base_name . '-' . mt_rand(100, 9999);
                        continue;
                    } else {
                        echo json_encode(["status" => "error", "code" => "username_taken", "message" => "Username is already taken. Please try another one."]);
                        exit;
                    }
                } else {
                    echo json_encode(["status" => "error", "message" => "Error updating username: " . $conn->error]);
                    exit;
                }
            }
        } catch (Exception $e) {
            if ($conn->errno == 1062 || (strpos($e->getMessage(), 'Duplicate entry') !== false)) {
                if ($auto) {
                    $display_name = $base_name . '-' . mt_rand(100, 9999);
                    continue;
                } else {
                    echo json_encode(["status" => "error", "code" => "username_taken", "message" => "Username is already taken. Please try another one."]);
                    exit;
                }
            } else {
                echo json_encode(["status" => "error", "message" => "Error updating username: " . $e->getMessage()]);
                exit;
            }
        }
    }
    
    if (!$success) {
        echo json_encode(["status" => "error", "message" => "Could not generate a unique username."]);
    }
}
elseif ($action === 'getAllUsers') {
    gtRequireAdminUser();
    $sql = "SELECT email, display_name, photo_url, preferred_languages, liked_songs, recent_plays, listening_preferences, created_at, updated_at FROM user_profiles ORDER BY created_at DESC";
    $result = $conn->query($sql);
    $users = [];

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $row['preferred_languages'] = json_decode($row['preferred_languages']);
            $row['liked_songs'] = json_decode($row['liked_songs']);
            $row['recent_plays'] = json_decode($row['recent_plays']);
            $row['listening_preferences'] = json_decode($row['listening_preferences']);
            $users[] = $row;
        }
    }
    
    echo json_encode([
        "status" => "success",
        "data" => $users
    ]);
}
elseif ($action === 'sendWelcomeEmail') {
    $fbUser = gtRequireFirebaseUser();
    $data = json_decode(file_get_contents("php://input"), true);
    $email = $conn->real_escape_string($fbUser['email']);
    $name = isset($data['name']) ? $conn->real_escape_string(trim($data['name'])) : $conn->real_escape_string($fbUser['name']);

    $force = !empty($data['force']);
    $chk = $conn->query("SELECT welcome_email_sent, display_name FROM user_profiles WHERE email = '$email'");
    if ($chk && $chk->num_rows > 0) {
        $row = $chk->fetch_assoc();
        if (!$force && (int)$row['welcome_email_sent'] === 1) {
            echo json_encode(["status" => "success", "message" => "Welcome email already sent previously"]);
            exit;
        }
        $displayName = !empty($name) ? $name : (!empty($row['display_name']) ? $row['display_name'] : '');
    } else {
        $displayName = $name;
        $cleanName = !empty($name) ? "'$name'" : "NULL";
        $conn->query("INSERT IGNORE INTO user_profiles (email, display_name) VALUES ('$email', $cleanName)");
    }

    $mailRes = GanaTubeMailer::sendWelcomeEmail($email, $displayName);
    if ($mailRes['success']) {
        $conn->query("UPDATE user_profiles SET welcome_email_sent = 1 WHERE email = '$email'");
        echo json_encode(["status" => "success", "message" => "Welcome email sent successfully"]);
    } else {
        echo json_encode(["status" => "error", "message" => $mailRes['error']]);
    }
}
elseif ($action === 'leaderboard') {
    // Allow Cloudflare Edge & Browser caching (5 min edge, 2 min browser)
    header_remove('Pragma');
    header_remove('Expires');
    header("Cache-Control: public, max-age=120, s-maxage=300, stale-while-revalidate=60");
    header("CDN-Cache-Control: max-age=300");

    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
    if ($limit < 1) $limit = 10;
    if ($limit > 50) $limit = 50;

    $reqEmailRaw = isset($_GET['email']) ? strtolower(trim((string)$_GET['email'])) : '';
    $reqEmail = !empty($reqEmailRaw) ? $conn->real_escape_string($reqEmailRaw) : '';

    // Private response only when caller specifically asks for personal email lookup
    if (!empty($reqEmailRaw)) {
        header("Cache-Control: private, max-age=60");
        header_remove("CDN-Cache-Control");
    }

    $topSql = "SELECT email, display_name, photo_url, custom_avatar_url, COALESCE(hide_profile_pic, 0) AS hide_profile_pic, COALESCE(total_plays, 0) AS total_plays, liked_songs
               FROM user_profiles
               WHERE COALESCE(total_plays, 0) > 0 AND COALESCE(is_closed, 0) = 0
               ORDER BY total_plays DESC, email ASC
               LIMIT $limit";
    $topRes = $conn->query($topSql);

    $leaders = [];
    $rank = 0;
    $myRank = null;
    $myPlays = 0;

    if ($topRes && $topRes->num_rows > 0) {
        while ($row = $topRes->fetch_assoc()) {
            $rank++;
            $emailLower = strtolower((string)$row['email']);
            $rawName = trim((string)($row['display_name'] ?? ''));
            if (empty($rawName)) {
                $prefix = explode('@', $emailLower)[0];
                $rawName = ucfirst(preg_replace('/[^a-zA-Z0-9 _.-]/', '', $prefix)) ?: 'Listener';
            }
            $likedArr = json_decode($row['liked_songs'] ?? '[]', true);
            $likedCount = is_array($likedArr) ? count($likedArr) : 0;
            $plays = (int)$row['total_plays'];
            $isMe = (!empty($reqEmailRaw) && $emailLower === $reqEmailRaw);
            if ($isMe) {
                $myRank = $rank;
                $myPlays = $plays;
            }
            $leaders[] = [
                'rank' => $rank,
                'name' => $rawName,
                'photo_url' => ((int)($row['hide_profile_pic'] ?? 0) === 1) ? null : (!empty($row['custom_avatar_url']) ? $row['custom_avatar_url'] : ($row['photo_url'] ?: null)),
                'total_plays' => $plays,
                'liked_count' => $likedCount,
                'uid' => substr(hash('sha256', $emailLower), 0, 12),
                'is_me' => $isMe
            ];
        }
    }

    $totalRes = $conn->query("SELECT COUNT(*) AS cnt FROM user_profiles WHERE COALESCE(total_plays, 0) > 0");
    $totalListeners = ($totalRes && ($tRow = $totalRes->fetch_assoc())) ? (int)$tRow['cnt'] : count($leaders);

    if (!empty($reqEmail) && $myRank === null) {
        $meRes = $conn->query("SELECT COALESCE(total_plays, 0) AS total_plays FROM user_profiles WHERE LOWER(email) = '$reqEmail' LIMIT 1");
        if ($meRes && ($mRow = $meRes->fetch_assoc())) {
            $myPlays = (int)$mRow['total_plays'];
            if ($myPlays > 0) {
                $rRes = $conn->query("SELECT COUNT(*) AS higher FROM user_profiles WHERE COALESCE(total_plays, 0) > $myPlays");
                $higher = ($rRes && ($rRow = $rRes->fetch_assoc())) ? (int)$rRow['higher'] : 0;
                $myRank = $higher + 1;
            }
        }
    }

    echo json_encode([
        'status' => 'success',
        'leaders' => $leaders,
        'total_listeners' => $totalListeners,
        'my_rank' => $myRank,
        'my_plays' => $myPlays
    ]);
}
elseif ($action === 'close_account') {
    $fbUser = gtRequireAuthUser($conn);
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $emailRaw = strtolower(trim($fbUser['email']));
    $email = $conn->real_escape_string($emailRaw);
    $reason = trim((string)($input['reason'] ?? 'Not specified'));
    $reasonOther = trim((string)($input['reason_other'] ?? ''));

    $reasonEsc = $conn->real_escape_string(mb_substr($reason, 0, 255));
    $reasonOtherEsc = $conn->real_escape_string(mb_substr($reasonOther, 0, 1000));

    $closedAt = date('Y-m-d H:i:s');
    $reactivateUntil = date('Y-m-d H:i:s', strtotime('+60 days'));

    // Ensure profile row exists
    $chk = $conn->query("SELECT display_name FROM user_profiles WHERE email = '$email' LIMIT 1");
    $displayName = '';
    if ($chk && $chk->num_rows > 0) {
        $row = $chk->fetch_assoc();
        $displayName = (string)($row['display_name'] ?? '');
        $conn->query("UPDATE user_profiles
                      SET is_closed = 1,
                          closed_at = '$closedAt',
                          reactivate_until = '$reactivateUntil',
                          close_reason = '$reasonEsc',
                          close_reason_other = '$reasonOtherEsc'
                      WHERE email = '$email'");
    } else {
        $displayName = (string)($fbUser['name'] ?? '');
        $nameEsc = $conn->real_escape_string($displayName);
        $conn->query("INSERT INTO user_profiles (email, display_name, is_closed, closed_at, reactivate_until, close_reason, close_reason_other, preferred_languages, liked_songs, recent_plays, listening_preferences)
                      VALUES ('$email', '$nameEsc', 1, '$closedAt', '$reactivateUntil', '$reasonEsc', '$reasonOtherEsc', '[]', '[]', '[]', '{}')");
    }

    // Save record in dedicated closed_accounts table
    $nameEsc = $conn->real_escape_string($displayName);
    $conn->query("INSERT INTO closed_accounts (email, display_name, reason, reason_other, closed_at, reactivate_until, status)
                  VALUES ('$email', '$nameEsc', '$reasonEsc', '$reasonOtherEsc', '$closedAt', '$reactivateUntil', 'closed')");

    // Send confirmation email via Hostinger SMTP
    $emailSent = false;
    try {
        $mailRes = GanaTubeMailer::sendAccountClosedEmail($emailRaw, $displayName, $reason, $reasonOther, $closedAt, $reactivateUntil);
        $emailSent = !empty($mailRes['success']);
    } catch (Throwable $e) {}

    echo json_encode([
        'status' => 'success',
        'message' => 'Your account has been closed. You can reactivate it within 60 days by signing back in.',
        'email' => $emailRaw,
        'closed_at' => $closedAt,
        'reactivate_until' => $reactivateUntil,
        'days_remaining' => 60,
        'email_sent' => $emailSent
    ]);
    exit;
}
elseif ($action === 'check_account_status') {
    $fbUser = gtRequireAuthUser($conn);
    $email = $conn->real_escape_string(strtolower(trim($fbUser['email'])));
    $res = $conn->query("SELECT is_closed, closed_at, reactivate_until, close_reason FROM user_profiles WHERE email = '$email' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        echo json_encode(['status' => 'success', 'is_closed' => false]);
        exit;
    }
    $row = $res->fetch_assoc();
    $isClosed = (!empty($row['is_closed']) && (int)$row['is_closed'] === 1);
    if (!$isClosed) {
        echo json_encode(['status' => 'success', 'is_closed' => false]);
        exit;
    }
    $now = time();
    $untilTs = !empty($row['reactivate_until']) ? strtotime($row['reactivate_until']) : 0;
    $daysLeft = $untilTs > $now ? (int)ceil(($untilTs - $now) / 86400) : 0;
    $expired = ($untilTs > 0 && $now > $untilTs);

    if ($expired) {
        $conn->query("UPDATE closed_accounts SET status = 'expired' WHERE email = '$email' AND status = 'closed'");
    }

    echo json_encode([
        'status' => 'success',
        'is_closed' => true,
        'expired' => $expired,
        'closed_at' => $row['closed_at'],
        'reactivate_until' => $row['reactivate_until'],
        'days_remaining' => $daysLeft,
        'reason' => $row['close_reason'] ?: ''
    ]);
    exit;
}
elseif ($action === 'reactivate_account') {
    $fbUser = gtRequireAuthUser($conn);
    $emailRaw = strtolower(trim($fbUser['email']));
    $email = $conn->real_escape_string($emailRaw);

    $res = $conn->query("SELECT is_closed, reactivate_until FROM user_profiles WHERE email = '$email' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Account not found.']);
        exit;
    }
    $row = $res->fetch_assoc();
    $now = time();
    $untilTs = !empty($row['reactivate_until']) ? strtotime($row['reactivate_until']) : 0;

    if (!empty($row['is_closed']) && (int)$row['is_closed'] === 1 && $untilTs > 0 && $now > $untilTs) {
        $conn->query("UPDATE closed_accounts SET status = 'expired' WHERE email = '$email' AND status = 'closed'");
        http_response_code(403);
        echo json_encode([
            'status' => 'error',
            'expired' => true,
            'message' => 'Your 60-day reactivation period has expired. This account can no longer be reactivated.'
        ]);
        exit;
    }

    $reactivatedAt = date('Y-m-d H:i:s');
    $nameRes = $conn->query("SELECT display_name FROM user_profiles WHERE email = '$email' LIMIT 1");
    $displayName = ($nameRes && ($nRow = $nameRes->fetch_assoc())) ? (string)($nRow['display_name'] ?? '') : '';

    $conn->query("UPDATE user_profiles
                  SET is_closed = 0,
                      closed_at = NULL,
                      reactivate_until = NULL,
                      close_reason = NULL,
                      close_reason_other = NULL
                  WHERE email = '$email'");
    $conn->query("UPDATE closed_accounts
                  SET status = 'reactivated',
                      reactivated_at = '$reactivatedAt'
                  WHERE email = '$email' AND status = 'closed'");

    // Send welcome-back reactivation email via Hostinger SMTP
    try {
        GanaTubeMailer::sendAccountReactivatedEmail($emailRaw, $displayName);
    } catch (Throwable $e) {}

    echo json_encode([
        'status' => 'success',
        'message' => 'Welcome back! Your account has been reactivated.'
    ]);
    exit;
}
else {
    echo json_encode(["status" => "error", "message" => "Invalid action"]);
}

$conn->close();
?>
