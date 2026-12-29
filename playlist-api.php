<?php
// Enable CORS for Angular App
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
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
require_once 'firebase_auth.php';

$action = isset($_GET['action']) ? $_GET['action'] : '';

// Function to generate a unique playlist ID
function generatePlaylistId() {
    return 'pl_' . substr(md5(uniqid(mt_rand(), true)), 0, 16);
}

$col_check_hide_pic = @$conn->query("SHOW COLUMNS FROM user_profiles LIKE 'hide_profile_pic'");
if ($col_check_hide_pic && $col_check_hide_pic->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN hide_profile_pic TINYINT(1) NOT NULL DEFAULT 0");
}
$col_check_custom_av = @$conn->query("SHOW COLUMNS FROM user_profiles LIKE 'custom_avatar_url'");
if ($col_check_custom_av && $col_check_custom_av->num_rows == 0) {
    @$conn->query("ALTER TABLE user_profiles ADD COLUMN custom_avatar_url VARCHAR(500) DEFAULT NULL");
}

if ($action === 'getPlaylists') {
    $fbUser = gtRequireAuthUser($conn);
    $email = $conn->real_escape_string($fbUser['email']);

    $sql = "
        SELECT p.playlist_id, p.playlist_name, p.is_public, p.songs, p.created_at, p.updated_at, 1 as is_owner, p.email as owner_email, u.display_name, COALESCE(NULLIF(u.custom_avatar_url, ''), u.photo_url) as owner_avatar, COALESCE(u.hide_profile_pic, 0) as hide_profile_pic, p.play_count
        FROM user_playlists p 
        LEFT JOIN user_profiles u ON p.email = u.email
        WHERE p.email = '$email'
        UNION
        SELECT p.playlist_id, p.playlist_name, p.is_public, p.songs, s.saved_at as created_at, p.updated_at, 0 as is_owner, p.email as owner_email, u.display_name, COALESCE(NULLIF(u.custom_avatar_url, ''), u.photo_url) as owner_avatar, COALESCE(u.hide_profile_pic, 0) as hide_profile_pic, p.play_count
        FROM saved_playlists s
        JOIN user_playlists p ON s.playlist_id = p.playlist_id
        LEFT JOIN user_profiles u ON p.email = u.email
        WHERE s.email = '$email'
        ORDER BY created_at DESC
    ";
    $result = $conn->query($sql);

    $playlists = [];
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $ownerName = !empty($row['display_name']) ? $row['display_name'] : explode('@', $row['owner_email'])[0];
            $isOwner = (bool)$row['is_owner'];
            $playlists[] = [
                "playlist_id" => $row['playlist_id'],
                "playlist_name" => $row['playlist_name'],
                "is_public" => (bool)$row['is_public'],
                "songs" => json_decode($row['songs']),
                "is_owner" => $isOwner,
                "owner_email" => $isOwner ? $row['owner_email'] : "",
                "owner" => $ownerName,
                "owner_avatar" => ((int)($row['hide_profile_pic'] ?? 0) === 1) ? null : (!empty($row['owner_avatar']) ? $row['owner_avatar'] : null),
                "play_count" => (int)$row['play_count'],
                "created_at" => $row['created_at'],
                "updated_at" => $row['updated_at']
            ];
        }
    }
    
    echo json_encode([
        "status" => "success",
        "data" => $playlists
    ]);
} 
elseif ($action === 'getPublicPlaylist') {
    $playlist_id = isset($_GET['playlist_id']) ? $conn->real_escape_string($_GET['playlist_id']) : '';
    $fbUser = gtVerifyFirebaseToken(gtGetBearerToken());
    $email = $fbUser ? $conn->real_escape_string($fbUser['email']) : '';
    
    if (empty($playlist_id)) {
        echo json_encode(["status" => "error", "message" => "Playlist ID is required"]);
        exit;
    }

    $sql = "SELECT p.playlist_id, p.email, p.playlist_name, p.is_public, p.songs, p.created_at, p.updated_at, p.play_count, u.display_name, COALESCE(NULLIF(u.custom_avatar_url, ''), u.photo_url) as owner_avatar, COALESCE(u.hide_profile_pic, 0) as hide_profile_pic 
            FROM user_playlists p 
            LEFT JOIN user_profiles u ON p.email = u.email 
            WHERE p.playlist_id = '$playlist_id'";
    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        
        if ((bool)$row['is_public'] || ($email !== '' && $row['email'] === $email)) {
            $isOwner = ($email !== '' && $row['email'] === $email);
            $ownerName = !empty($row['display_name']) ? $row['display_name'] : explode('@', $row['email'])[0];
            echo json_encode([
                "status" => "success",
                "data" => [
                    "playlist_id" => $row['playlist_id'],
                    "playlist_name" => $row['playlist_name'],
                    "is_public" => (bool)$row['is_public'],
                    "songs" => json_decode($row['songs']),
                    "owner" => $ownerName,
                    "owner_avatar" => ((int)($row['hide_profile_pic'] ?? 0) === 1) ? null : (!empty($row['owner_avatar']) ? $row['owner_avatar'] : null),
                    "is_owner" => $isOwner,
                    "owner_email" => $isOwner ? $row['email'] : "",
                    "play_count" => (int)$row['play_count'],
                    "created_at" => $row['created_at'],
                    "updated_at" => $row['updated_at']
                ]
            ]);
        } else {
            echo json_encode(["status" => "error", "message" => "This playlist is private"]);
        }
    } else {
        // Fallback: Check ManageGT custom_playlists in app_settings table
        $customRes = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'custom_playlists'");
        $foundCustom = null;
        if ($customRes && $customRes->num_rows > 0) {
            $customRow = $customRes->fetch_assoc();
            $customData = json_decode($customRow['setting_value'], true);
            if (is_array($customData)) {
                foreach ($customData as $lang => $playlists) {
                    if (is_array($playlists)) {
                        foreach ($playlists as $pl) {
                            if (isset($pl['id']) && $pl['id'] === $playlist_id) {
                                $foundCustom = $pl;
                                break 2;
                            }
                        }
                    }
                }
            }
        }

        if ($foundCustom) {
            echo json_encode([
                "status" => "success",
                "data" => [
                    "playlist_id" => $foundCustom['id'],
                    "playlist_name" => $foundCustom['title'] ?? 'Playlist',
                    "is_public" => true,
                    "songs" => $foundCustom['songs'] ?? [],
                    "owner" => "GanaTube",
                    "owner_email" => "",
                    "play_count" => 0,
                    "created_at" => date('Y-m-d H:i:s'),
                    "updated_at" => date('Y-m-d H:i:s')
                ]
            ]);
        } else {
            echo json_encode(["status" => "error", "message" => "Playlist not found"]);
        }
    }
}
elseif ($action === 'getAllPublicPlaylists') {
    // Optional: filter by search query
    $query = isset($_GET['q']) ? $conn->real_escape_string($_GET['q']) : '';
    
    $sql = "SELECT p.playlist_id, p.email, p.playlist_name, p.is_public, p.songs, p.created_at, p.updated_at, p.play_count, u.display_name, COALESCE(NULLIF(u.custom_avatar_url, ''), u.photo_url) as owner_avatar, COALESCE(u.hide_profile_pic, 0) as hide_profile_pic 
            FROM user_playlists p 
            LEFT JOIN user_profiles u ON p.email = u.email 
            WHERE p.is_public = 1";
            
    if (!empty($query)) {
        $sql .= " AND p.playlist_name LIKE '%$query%'";
    }
    
    $sql .= " ORDER BY p.created_at DESC LIMIT 50";
    
    $result = $conn->query($sql);
    
    $playlists = [];
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $ownerName = !empty($row['display_name']) ? $row['display_name'] : explode('@', $row['email'])[0];
            $playlists[] = [
                "playlist_id" => $row['playlist_id'],
                "playlist_name" => $row['playlist_name'],
                "is_public" => (bool)$row['is_public'],
                "songs" => json_decode($row['songs']),
                "owner" => $ownerName,
                "owner_avatar" => ((int)($row['hide_profile_pic'] ?? 0) === 1) ? null : (!empty($row['owner_avatar']) ? $row['owner_avatar'] : null),
                "play_count" => (int)($row['play_count'] ?? 0),
                "created_at" => $row['created_at'],
                "updated_at" => $row['updated_at']
            ];
        }
    }
    
    echo json_encode([
        "status" => "success",
        "data" => $playlists
    ]);
}
elseif ($action === 'createPlaylist') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true);
    
    $email = $conn->real_escape_string($fbUser['email']);
    $playlist_name = isset($data['playlist_name']) ? $conn->real_escape_string($data['playlist_name']) : 'New Playlist';
    $is_public = isset($data['is_public']) ? (int)$data['is_public'] : 0;
    $songs = isset($data['songs']) ? $conn->real_escape_string(json_encode($data['songs'])) : '[]';

    $playlist_id = generatePlaylistId();
    $sql = "INSERT INTO user_playlists (playlist_id, email, playlist_name, is_public, songs) 
            VALUES ('$playlist_id', '$email', '$playlist_name', $is_public, '$songs')";

    if ($conn->query($sql) === TRUE) {
        echo json_encode([
            "status" => "success", 
            "message" => "Playlist created successfully",
            "data" => [
                "playlist_id" => $playlist_id,
                "playlist_name" => $playlist_name,
                "is_public" => (bool)$is_public,
                "songs" => json_decode(stripslashes($songs)),
                "created_at" => date("Y-m-d H:i:s"),
                "updated_at" => date("Y-m-d H:i:s")
            ]
        ]);
    } else {
        echo json_encode(["status" => "error", "message" => "Error creating playlist: " . $conn->error]);
    }
} 
elseif ($action === 'updatePlaylist') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true);
    
    $playlist_id = isset($data['playlist_id']) ? $conn->real_escape_string($data['playlist_id']) : '';
    $email = $conn->real_escape_string($fbUser['email']);
    
    if (empty($playlist_id)) {
        echo json_encode(["status" => "error", "message" => "Playlist ID is required"]);
        exit;
    }

    // Prepare update fields dynamically based on what was sent
    $updates = [];
    if (isset($data['playlist_name'])) {
        $updates[] = "playlist_name = '" . $conn->real_escape_string($data['playlist_name']) . "'";
    }
    if (isset($data['is_public'])) {
        $updates[] = "is_public = " . (int)$data['is_public'];
    }
    if (isset($data['songs'])) {
        $updates[] = "songs = '" . $conn->real_escape_string(json_encode($data['songs'])) . "'";
    }

    if (empty($updates)) {
        echo json_encode(["status" => "error", "message" => "No fields to update"]);
        exit;
    }

    $sql = "UPDATE user_playlists SET " . implode(', ', $updates) . " WHERE playlist_id = '$playlist_id' AND email = '$email'";

    if ($conn->query($sql) === TRUE) {
        // Fetch updated data to return (strictly scoped to owner email)
        $res = $conn->query("SELECT * FROM user_playlists WHERE playlist_id = '$playlist_id' AND email = '$email'");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            echo json_encode(["status" => "error", "message" => "Playlist not found or you don't have permission"]);
            exit;
        }
        
        echo json_encode([
            "status" => "success", 
            "message" => "Playlist updated successfully",
            "data" => [
                "playlist_id" => $row['playlist_id'],
                "playlist_name" => $row['playlist_name'],
                "is_public" => (bool)$row['is_public'],
                "songs" => json_decode($row['songs']),
                "created_at" => $row['created_at'],
                "updated_at" => $row['updated_at']
            ]
        ]);
    } else {
        echo json_encode(["status" => "error", "message" => "Error updating playlist: " . $conn->error]);
    }
} 
elseif ($action === 'deletePlaylist') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true);
    
    $playlist_id = isset($data['playlist_id']) ? $conn->real_escape_string($data['playlist_id']) : '';
    $email = $conn->real_escape_string($fbUser['email']);
    
    if (empty($playlist_id)) {
        echo json_encode(["status" => "error", "message" => "Playlist ID is required"]);
        exit;
    }

    $deleted = false;

    // 1. If user is owner, delete from user_playlists and also cleanup saved_playlists references
    $resOwner = $conn->query("DELETE FROM user_playlists WHERE playlist_id = '$playlist_id' AND email = '$email'");
    if ($resOwner && $conn->affected_rows > 0) {
        $deleted = true;
        $conn->query("DELETE FROM saved_playlists WHERE playlist_id = '$playlist_id'");
    }

    // 2. Also attempt removal from saved_playlists (if it was a saved playlist)
    $resSaved = $conn->query("DELETE FROM saved_playlists WHERE email = '$email' AND playlist_id = '$playlist_id'");
    if ($resSaved && $conn->affected_rows > 0) {
        $deleted = true;
    }

    // 3. If neither table had rows for this user, check if playlist exists at all
    if (!$deleted) {
        $checkExist = $conn->query("SELECT id FROM user_playlists WHERE playlist_id = '$playlist_id'");
        if (!$checkExist || $checkExist->num_rows == 0) {
            // Already completely gone from database - return success so client clears its UI
            echo json_encode(["status" => "success", "message" => "Playlist deleted"]);
            exit;
        }
        // Exists in user_playlists, but owned by someone else and not in saved_playlists
        echo json_encode(["status" => "error", "message" => "You don't have permission to delete this playlist"]);
        exit;
    }

    echo json_encode(["status" => "success", "message" => "Playlist deleted successfully"]);
}
elseif ($action === 'getPublicPlaylists') {
    // Optional endpoint for future feature: Get all public playlists
    $sql = "SELECT p.playlist_id, p.playlist_name, p.email, p.songs, p.created_at, p.updated_at, u.display_name 
            FROM user_playlists p 
            LEFT JOIN user_profiles u ON p.email = u.email 
            WHERE p.is_public = 1 
            ORDER BY p.created_at DESC LIMIT 50";
    $result = $conn->query($sql);
    $playlists = [];
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $ownerName = !empty($row['display_name']) ? $row['display_name'] : explode('@', $row['email'])[0];
            $playlists[] = [
                "playlist_id" => $row['playlist_id'],
                "playlist_name" => $row['playlist_name'],
                "creator" => $ownerName,
                "songs" => json_decode($row['songs']),
                "created_at" => $row['created_at'],
                "updated_at" => $row['updated_at']
            ];
        }
    }
    echo json_encode([
        "status" => "success",
        "data" => $playlists
    ]);
}
elseif ($action === 'savePlaylist') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true);
    
    $playlist_id = isset($data['playlist_id']) ? $conn->real_escape_string($data['playlist_id']) : '';
    $email = $conn->real_escape_string($fbUser['email']);
    $playlist_name = isset($data['playlist_name']) ? $conn->real_escape_string($data['playlist_name']) : '';
    $songs = isset($data['songs']) && is_array($data['songs']) ? $conn->real_escape_string(json_encode($data['songs'])) : '[]';
    
    if (empty($playlist_id)) {
        echo json_encode(["status" => "error", "message" => "Playlist ID is required"]);
        exit;
    }

    // Check if playlist exists in user_playlists
    $checkRes = $conn->query("SELECT id FROM user_playlists WHERE playlist_id = '$playlist_id'");
    if ($checkRes && $checkRes->num_rows == 0 && !empty($playlist_name)) {
        // It's a YouTube playlist or external, create an entry in user_playlists
        // so that the JOIN in getPlaylists works.
        $conn->query("INSERT INTO user_playlists (playlist_id, email, playlist_name, is_public, songs) VALUES ('$playlist_id', 'youtube@ganatube.in', '$playlist_name', 1, '$songs')");
    }

    $sql = "INSERT INTO saved_playlists (email, playlist_id) VALUES ('$email', '$playlist_id')";

    if ($conn->query($sql) === TRUE) {
        echo json_encode(["status" => "success", "message" => "Playlist saved successfully"]);
    } else {
        if ($conn->errno == 1062) {
            echo json_encode(["status" => "success", "message" => "Playlist already saved"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Error saving playlist: " . $conn->error]);
        }
    }
}
elseif ($action === 'unsavePlaylist') {
    $fbUser = gtRequireAuthUser($conn);
    $data = json_decode(file_get_contents("php://input"), true);
    
    $playlist_id = isset($data['playlist_id']) ? $conn->real_escape_string($data['playlist_id']) : '';
    $email = $conn->real_escape_string($fbUser['email']);
    
    if (empty($playlist_id)) {
        echo json_encode(["status" => "error", "message" => "Playlist ID is required"]);
        exit;
    }

    $conn->query("DELETE FROM saved_playlists WHERE email = '$email' AND playlist_id = '$playlist_id'");
    echo json_encode(["status" => "success", "message" => "Playlist unsaved successfully"]);
}
elseif ($action === 'incrementPlayCount') {
    // Disabled to eliminate database writes and server traffic
    echo json_encode(["status" => "success", "disabled" => true]);
    exit;
}
else {
    echo json_encode(["status" => "error", "message" => "Invalid action"]);
}

$conn->close();
?>
