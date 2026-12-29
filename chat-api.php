<?php
// ============================================================
// GanaTube Community Chat API (YouTube Live Chat style)
// Tables: gt_chat_messages, gt_chat_presence  (see chat_tables.sql)
// Deploy: manageads.ganatube.in par upload karo (user-api.php ke side me)
// ============================================================
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/firebase_auth.php';
if (is_file(__DIR__ . '/badge_helpers.php')) {
    require_once __DIR__ . '/badge_helpers.php';
}
$conn->set_charset("utf8mb4");
@$conn->query("SET time_zone = '+05:30'");

$action = $_GET['action'] ?? '';
$data = json_decode(file_get_contents('php://input'), true) ?: [];

// ── Helpers ──────────────────────────────────────────────────
function respond($status_code, $payload) {
    http_response_code($status_code);
    echo json_encode($payload);
    exit();
}

function chat_client_ip() {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP']
        ?? $_SERVER['HTTP_X_REAL_IP']
        ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]) : '')
        ?? ($_SERVER['REMOTE_ADDR'] ?? '');
    return preg_replace('/^::ffff:/', '', $ip);
}

// Permanent IP ban: gt_chat_bans table me IP daalo (ya env CHAT_BANNED_IPS handled by server)
function chat_is_banned(mysqli $conn) {
    $ip = chat_client_ip();
    if ($ip === '') return false;
    $stmt = @$conn->prepare("SELECT id FROM gt_chat_bans WHERE ip_address = ? LIMIT 1");
    if (!$stmt) return false; // table abhi bani nahi ho to fail-open
    $stmt->bind_param("s", $ip);
    $stmt->execute();
    $banned = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $banned;
}

function chat_get_mod_profile(mysqli $conn) {
    $out = ["name" => "GTMod", "avatar" => null];
    $res = @$conn->query("SELECT setting_key, setting_value FROM gt_chat_settings WHERE setting_key IN ('mod_name', 'mod_avatar')");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            if ($row['setting_key'] === 'mod_name' && !empty($row['setting_value'])) $out['name'] = $row['setting_value'];
            if ($row['setting_key'] === 'mod_avatar' && !empty($row['setting_value'])) $out['avatar'] = $row['setting_value'];
        }
    }
    return $out;
}

function chat_normalize_bg_image($raw) {
    $val = trim((string)($raw ?? ''));
    if ($val === '') return [true, null, null];
    if (strlen($val) > 500) return [false, null, "Background image URL is too long."];
    if (preg_match('/^\/(?:api\/chat\/)?uploads\/[a-zA-Z0-9._-]+$/', $val) === 1 || preg_match('/^https?:\/\/[^\s"\'<>()\\\\]+$/i', $val) === 1) {
        return [true, $val, null];
    }
    return [false, null, "Invalid background image URL. Use an http(s) URL or upload an image."];
}

function chat_normalize_opacity($raw, $fallback = 35) {
    if ($raw === null || $raw === '') return $fallback;
    if (!is_numeric($raw)) return $fallback;
    return max(0, min(100, intval(round(floatval($raw)))));
}

function chat_normalize_hex_color($raw) {
    $val = trim((string)($raw ?? ''));
    if ($val === '') return [true, null, null];
    if (!preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $val, $m)) {
        return [false, null, "Color must be a valid hex value like #000000 or #F50919."];
    }
    $hex = strtolower($m[1]);
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    return [true, '#' . $hex, null];
}

function chat_theme_cache_path() {
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_chat_theme_' . md5(__DIR__) . '.json';
}

function chat_write_theme_cache(array $theme) {
    $payload = json_encode(["ts" => time(), "theme" => $theme]);
    if ($payload !== false) {
        @file_put_contents(chat_theme_cache_path(), $payload, LOCK_EX);
    }
}

function chat_get_theme(mysqli $conn) {
    $cachePath = chat_theme_cache_path();
    $cachedRaw = @file_get_contents($cachePath);
    if ($cachedRaw !== false) {
        $cached = @json_decode($cachedRaw, true);
        if (is_array($cached) && !empty($cached['ts']) && (time() - intval($cached['ts'])) < 60 && is_array($cached['theme'] ?? null)) {
            return $cached['theme'];
        }
    }
    $out = [
        "bg_image" => null,
        "bg_opacity" => 35,
        "bg_color" => null,
        "me_bubble_color" => null,
        "others_bubble_color" => null,
        "light_bg_opacity" => 25,
        "light_bg_color" => null,
        "light_me_bubble_color" => null,
        "light_others_bubble_color" => null,
    ];
    $res = @$conn->query("SELECT setting_key, setting_value FROM gt_chat_settings WHERE setting_key IN ('chat_bg_image', 'chat_bg_opacity', 'chat_bg_color', 'chat_me_bubble_color', 'chat_others_bubble_color', 'chat_light_bg_opacity', 'chat_light_bg_color', 'chat_light_me_bubble_color', 'chat_light_others_bubble_color')");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $k = $row['setting_key'];
            $v = $row['setting_value'];
            if ($k === 'chat_bg_image' && !empty($v)) {
                [$ok, $clean] = chat_normalize_bg_image($v);
                if ($ok) $out['bg_image'] = $clean;
            } elseif ($k === 'chat_bg_opacity' && $v !== null && $v !== '') {
                $out['bg_opacity'] = chat_normalize_opacity($v, 35);
            } elseif ($k === 'chat_bg_color' && !empty($v)) {
                [$ok, $clean] = chat_normalize_hex_color($v);
                if ($ok) $out['bg_color'] = $clean;
            } elseif ($k === 'chat_me_bubble_color' && !empty($v)) {
                [$ok, $clean] = chat_normalize_hex_color($v);
                if ($ok) $out['me_bubble_color'] = $clean;
            } elseif ($k === 'chat_others_bubble_color' && !empty($v)) {
                [$ok, $clean] = chat_normalize_hex_color($v);
                if ($ok) $out['others_bubble_color'] = $clean;
            } elseif ($k === 'chat_light_bg_opacity' && $v !== null && $v !== '') {
                $out['light_bg_opacity'] = chat_normalize_opacity($v, 25);
            } elseif ($k === 'chat_light_bg_color' && !empty($v)) {
                [$ok, $clean] = chat_normalize_hex_color($v);
                if ($ok) $out['light_bg_color'] = $clean;
            } elseif ($k === 'chat_light_me_bubble_color' && !empty($v)) {
                [$ok, $clean] = chat_normalize_hex_color($v);
                if ($ok) $out['light_me_bubble_color'] = $clean;
            } elseif ($k === 'chat_light_others_bubble_color' && !empty($v)) {
                [$ok, $clean] = chat_normalize_hex_color($v);
                if ($ok) $out['light_others_bubble_color'] = $clean;
            }
        }
        chat_write_theme_cache($out);
    }
    return $out;
}

function chat_upsert_setting(mysqli $conn, $key, $value) {
    $stmt = @$conn->prepare("INSERT INTO gt_chat_settings (setting_key, setting_value) VALUES (?, ?)
                             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    if (!$stmt) {
        @$conn->query("CREATE TABLE IF NOT EXISTS gt_chat_settings (setting_key VARCHAR(64) PRIMARY KEY, setting_value TEXT NULL)");
        $stmt = @$conn->prepare("INSERT INTO gt_chat_settings (setting_key, setting_value) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    }
    if ($stmt) {
        $stmt->bind_param("ss", $key, $value);
        $stmt->execute();
        $stmt->close();
    }
}

function chat_require_admin(mysqli $conn, array $data) {
    $pwd = trim((string)($_GET['pwd'] ?? ($data['pwd'] ?? '')));
    if ($pwd === '') respond(401, ["status" => "error", "message" => "Admin password required."]);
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
    respond(403, ["status" => "error", "message" => "Unauthorized admin credentials."]);
}

function chat_require_not_banned(mysqli $conn, $uid = '') {
    if (chat_is_banned($conn)) {
        respond(403, ["status" => "error", "message" => "You are permanently blocked from GanaTube chat due to guideline violation."]);
    }
    if ($uid !== '') {
        $stmt = @$conn->prepare("SELECT id FROM gt_chat_bans WHERE user_uid = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $uid);
            $stmt->execute();
            $banned = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if ($banned) {
                respond(403, ["status" => "error", "message" => "Your account is banned from GanaTube chat."]);
            }
        }
    }
}

// Guidelines gate: bina tick/agree ke koi message ya heartbeat nahi jayegi.
function chat_require_guidelines(array $data) {
    $accepted = ($data['guidelines_accepted'] ?? false) === true || ($data['guidelines_accepted'] ?? '') === 'true' || ($data['guidelines_accepted'] ?? '') === '1';
    if (!$accepted) {
        respond(403, ["status" => "error", "message" => "Please read and accept the chat guidelines first."]);
    }
}

// ── AutoMod: URL blocking, Bad words (Hindi/Devanagari/English), Spam auto-mute ──
function chat_automod_bad_words() {
    $jsonPath = __DIR__ . '/chat-bad-words.json';
    if (!file_exists($jsonPath)) {
        $jsonPath = __DIR__ . '/src/app/data/chat-bad-words.json';
    }
    if (file_exists($jsonPath)) {
        $parsed = json_decode(@file_get_contents($jsonPath), true);
        if (is_array($parsed)) {
            return $parsed;
        }
    }
    return [
        "hindi_roman" => ["aad","aand","bahenchod","behenchod","bhenchod","bhenchodd","bc","b.c.","bakchod","bakchodd","bakchodi","bevda","bewda","bevdey","bewday","bevakoof","bevkoof","bevkuf","bewakoof","bewkoof","bewkuf","bhadua","bhaduaa","bhadva","bhadvaa","bhadwa","bhadwaa","bhosada","bhosda","bhosdaa","bhosdike","bhonsdike","bsdk","b.s.d.k","bhosdiki","bhosdiwala","bhosdiwale","bhosadchodal","bhosadchod","bhosarchodal","babbe","babbey","bube","bubey","bur","burr","buurr","buur","charsi","chooche","choochi","chuchi","chhod","chod","chodd","chudne","chudney","chudwa","chudwaa","chudwane","chudwaane","choot","chut","chute","chutia","chutiya","chutiye","chuttad","chutad","dalaal","dalal","dalle","dalley","fattu","gadha","gadhe","gadhalund","gaand","gand","gandu","gandfat","gandfut","gandiya","gandiye","goo","gu","gote","gotey","gotte","hag","haggu","hagne","hagney","harami","haramjada","haraamjaada","haramzyada","haraamzyaada","haraamjaade","haraamzaade","haraamkhor","haramkhor","jhat","jhaat","jhaatu","jhatu","kutta","kutte","kuttey","kutia","kutiya","kuttiya","kutti","landi","landy","laude","laudey","laura","lora","lauda","ling","loda","lode","lund","launda","lounde","laundey","laundi","loundi","laundiya","loundiya","lulli","maar","maro","marunga","madarchod","madarchodd","madarchood","madarchoot","madarchut","mc","m.c.","mamme","mammey","moot","mut","mootne","mutne","mooth","muth","nunni","nunnu","paaji","paji","pesaab","pesab","peshaab","peshab","pilla","pillay","pille","pilley","pisaab","pisab","pkmkb","porkistan","raand","rand","randi","randy","suar","tatte","tatti","tatty","ullu"],
        "hindi_devanagari" => ["आंड़","आंड","आँड","बहनचोद","बेहेनचोद","भेनचोद","बकचोद","बकचोदी","बेवड़ा","बेवड़े","बेवकूफ","भड़ुआ","भड़वा","भोसड़ा","भोसड़ीके","भोसड़ीकी","भोसड़ीवाला","भोसड़ीवाले","भोसरचोदल","भोसड़चोडल","भोसड़चोद","भोसदचोद","भोसड़ाचोदल","भोसड़ाचोद","बब्बे","बूबे","बुर","चरसी","चूचे","चूची","चुची","चोद","चुदने","चुदवा","चुदवाने","चूत","चूतिया","चुटिया","चूतिये","चुत्तड़","चूत्तड़","चुट्टड़","दलाल","दलले","फट्टू","गधा","गधे","गधालंड","गांड","गांडू","गंडफट","गंडिया","गंडिये","गू","गोटे","हग","हग्गू","हगने","हरामी","हरामजादा","हरामज़ादा","हरामजादे","हरामज़ादे","हरामखोर","झाट","झाटू","कुत्ता","कुत्ते","कुतिया","कुटिया","कुत्ती","लेंडी","लोड़े","लौड़े","लौड़ा","लोड़ा","लौडा","लिंग","लोडा","लोडे","लंड","लौंडा","लौंडे","लॉन्डे","लौंडी","लौंडिया","लुल्ली","मार","मारो","मारूंगा","मादरचोद","मादरचूत","मादरचुट","मादरचुत","मम्मे","मूत","मुत","मूतने","मुतने","मूठ","मुठ","मुथ","नुन्नी","नुननी","नुनु","नुननु","पाजी","पेसाब","पैसाब","पेशाब","पिल्ला","पिल्ले","पिसाब","पोरकिस्तान","रांड","रैंड","रंडी","रैंडी","सुअर","सूअर","टट्टे","टट्टी","उल्लू"],
        "english" => ["fuck","fucking","fucked","fucker","fuckers","motherfucker","motherfuckers","motherfucking","mf","mfer","shit","shitty","shitting","bullshit","bullshitter","horseshit","dipshit","dumbshit","batshit","shithead","shitface","shitbag","shitshow","shitstorm","asshole","assholes","ass","asswipe","jackass","dumbass","smartass","badass","arsehole","arse","bastard","bastards","bitch","bitches","bitchy","bitching","son of a bitch","sob","bitchass","bitchslap","bitchboy","bitchface","bastardized","cunt","cunts","cuntface","cuntbag","pussy","pussies","pussyhole","dick","dicks","dickhead","dickheads","dickface","dickwad","dickweed","dickbag","dickless","dickish","cock","cocks","cocksucker","cocksucking","cockhead","cockface","cockroach","cocky","prick","pricks","prickhead","twat","twats","wanker","wankers","wanking","wank","knobhead","bellend","tosser","sod","bugger","bollocks","bloody hell","piss","pissed","pissing","pisser","pisshead","piss off","pissy","pisspot","damn","damned","goddamn","goddammit","dammit","hell","hellhole","holy shit","crap","crappy","crapper","craphead","crud","fart","farts","fartface","douche","douchebag","douchebags","douchecanoe","scumbag","scumbags","sleazebag","dirtbag","trashbag","jackhole","asshat","fuckwit","shitwit","nitwit","dimwit","halfwit","dipwad","fuckwad","shitwad","fuckface","shitfaced","fucked up","clusterfuck","mindfuck","fuckup","fucknut","fuckboy","fuckboi","fuckgirl","fucktard","retard","retarded","moron","moronic","idiot","idiotic","imbecile","cretin","dumbfuck","dumbfucker","dumb bitch","stupid bitch","stupid fuck","stupid asshole","ugly bitch","fat bitch","fatass","lazyass","jackoff","jerkoff","jerkwad","jerk","jerks","loser","pathetic loser","lowlife","trash","trashy","filthy","disgusting","pervert","perverted","creep","creeper","sicko","freak","freakshow","weirdo","psycho","psychopath","sociopath","lunatic","maniac","nutjob","dumb clown","clown","clownass","clownface","goofball","tool","toolbox","dipstick","meathead","bonehead","blockhead","airhead","knucklehead","numbskull","pinhead","lardass","fatso","pig","pigface","hog","ugly bastard","ugly motherfucker","waste of space","worthless","good for nothing","scumbag loser","pathetic","pathetic fuck","coward","cowardly","weakling","pussyboy","crybaby","snowflake","simp","incel","neckbeard","virgin loser","cuck","cucked","cuckold","cuckboy","beta male","soyboy","loserboy","clown world","dumbassery","bullshit artist","fraud","fake bastard","lying bastard","filthy bastard","dirty bastard","dirty slut","slut","sluts","slutty","slutbag","whore","whores","whoring","whorish","hoe","hoes","ho","skank","skanky","tramp","harlot","floozy","thot","thots","sket","slag","skag","bimbo","bimbos","gold digger","homewrecker","slutface","cum","cumming","cummed","cumshot","cumshots","cumdumpster","cumrag","cumbag","cumbucket","cumsucker","semen","sperm","jizz","jizzed","jizzing","nut","nuts","nutting","balls","ballsy","ballbag","ballsack","scrotum","testicles","nutsack","cockslut","fuckslut","asslicker","asslicking","dickrider","dick riding","cockrider","suck my dick","suck it","suck me","eat shit","eat dick","eat a dick","go fuck yourself","fuck off","shove it","up yours","screw you","screw off","get fucked","get bent","kiss my ass","bite me","blow me","blowjob","blowjobber","handjob","rimjob","gangbang","gangbanged","threesome","orgy","horny","horndog","perv","pervy","fetish","kink","kinky","dildo","vibrator","masturbation","masturbate","masturbating","masturbator","porn","porno","pornography","pornstar","sex","sexual","sexting","nude","nudes","naked","nudity","tits","titties","boobies","boobs","boob","breast","breasts","nipple","nipples","areola","vajayjay","vagina","vag","vulva","clit","clitoris","clitty","labia","uterus","penis","pecker","dong","shaft","foreskin","boner","erection","hardon","horny bastard","blue balls","wet dream","sex toy","anal","anus","butthole","butt hole","buttfuck","buttsex","sodomy","oral sex","anal sex","deepthroat","deep throat","fellatio","cunnilingus","squirting","creampie","facial","bukkake","hentai","incest","bestiality","necrophilia","rape","rapist","raping","raped","molest","molester","molestation","pedophile","pedophilia","predator","child molester","groomer","grooming","perv alert","sexual predator","bastard child","illegitimate","bastard son","bastard daughter","motherless","fatherless","motherless bastard","fuck your mother","your mom","yo mama","mama joke","fatherfucker","motherless fuck","bloody bastard","bloody asshole","goddamn idiot","fucking idiot","fucking moron","fucking loser","fucking clown","fucking retard","absolute idiot","absolute moron","piece of shit","pile of shit","sack of shit","steaming shit","shit eater","shit for brains","brainless idiot","brain dead","braindead","noob","scrub","sucka","sucker","suckers","suck","sucks","sucky","lameass","dumbass clown","dumbfuck clown","cocky bastard","arrogant prick","filthy pig","dirty pig","bastard face","ass clown","fuck clown","shit clown","clown fucker","fuckhead","fuckheads","shitstain","piss stain","douche nozzle","douche rocket","twatwaffle","fucknugget","shit nugget","cum stain","jizz stain","skidmark","turd","turds","turdface","turd brain","crapweasel","shitweasel","fuckweasel","ass munch","assmuncher","ass kisser","asskisser","ass goblin","ass gobbler","butt munch","butt muncher","buttface","buttwipe","buttlicker","butthead","butthurt","anal retentive","cockbite","cockbiter","cock jockey","cock monger","dick muncher","dick sucker","dick sucking","dickhead loser","pussy eater","pussy licking","pussy licker","cunt sucker","cunt licking","cunt licker","cunt muncher","fuck machine","fuck toy","sex addict","perv bastard","horny fuck","dirty fucker","nasty fucker","nasty bitch","nasty cunt","filthy cunt","filthy whore","dirty whore","slut monkey","skank bitch","hoe bag","hoe ass","whore bag","whore face","trash human","human garbage","waste of oxygen","brainless fuck","useless fuck","fucking scumbag","toxic asshole","disgusting bastard","filthy asshole","motherfucking idiot","motherfucking bastard","son of a whore","son of a cunt","bastard asshole","fucking asshole","fucking bitch","fucking cunt","fucking dick","fucking prick","fuck you","fuck yeah","fuck no","what the fuck","who the fuck","why the fuck","how the fuck","shut the fuck up","stfu","gtfo","wtf","ffs","lmfao","lmao","pos","fubar","af","bs"]
    ];
}

function chat_contains_url($text) {
    $tlds = 'com|in|net|org|co|io|me|tv|gg|ly|bit|app|dev|xyz|info|biz|edu|gov|uk|us|pk|bd|ae|club|online|site|store|tech|live|link|click|top|icu|pro|ai|fm|to|cc|ws|gl|be|de|fr|ru|jp|cn|br|au|ca|nl|se|no|ch|it|es|pl|tr|id|ph|vn|th|my|sg|za|ng|ke';
    $pattern = '/(?:https?:\/\/|ftp:\/\/|www\.)\S+|ganatube(?:\s*\.\s*|\s+dot\s+)(?:in|com|app|live|net|org)\b|\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:' . $tlds . ')\b(?:\/\S*)?|\b(?:\d{1,3}\.){3}\d{1,3}(?::\d+)?(?:\/\S*)?/i';
    return preg_match($pattern, $text) === 1;
}

function chat_get_keyword_overrides(mysqli $conn) {
    $out = [
        "added" => ["hindi_roman" => [], "hindi_devanagari" => [], "english" => []],
        "removed" => [],
    ];
    $res = @$conn->query("SELECT keyword, category, action FROM gt_chat_keywords ORDER BY id DESC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $kw = trim((string)($r['keyword'] ?? ''));
            if ($kw === '') continue;
            if ($r['action'] === 'allow') {
                $out['removed'][] = $kw;
            } elseif (isset($out['added'][$r['category']])) {
                $out['added'][$r['category']][] = $kw;
            }
        }
    }
    return $out;
}

function chat_contains_bad_word(mysqli $conn, $text) {
    $lists = chat_automod_bad_words();
    $overrides = chat_get_keyword_overrides($conn);
    $removedLower = array_flip(array_map('mb_strtolower', $overrides['removed']));

    $latin = array_unique(array_filter(array_merge(
        $lists['hindi_roman'] ?? [],
        $lists['english'] ?? [],
        $overrides['added']['hindi_roman'] ?? [],
        $overrides['added']['english'] ?? []
    )));
    $latin = array_values(array_filter($latin, function($w) use ($removedLower) {
        return !isset($removedLower[mb_strtolower(trim($w))]);
    }));
    usort($latin, function($a, $b) { return strlen($b) - strlen($a); });
    if (!empty($latin)) {
        $alt = implode('|', array_map(function($w) { return preg_quote($w, '/'); }, $latin));
        if (@preg_match('/(?<![a-z0-9])(?:' . $alt . ')(?![a-z0-9])/iu', $text) === 1) {
            return true;
        }
    }
    $dev = array_unique(array_filter(array_merge(
        $lists['hindi_devanagari'] ?? [],
        $overrides['added']['hindi_devanagari'] ?? []
    )));
    $dev = array_values(array_filter($dev, function($w) use ($removedLower) {
        return !isset($removedLower[mb_strtolower(trim($w))]);
    }));
    usort($dev, function($a, $b) { return mb_strlen($b) - mb_strlen($a); });
    if (!empty($dev)) {
        $alt = implode('|', array_map(function($w) { return preg_quote($w, '/'); }, $dev));
        if (@preg_match('/(?<![\p{L}\p{N}])(?:' . $alt . ')(?![\p{L}\p{N}])/u', $text) === 1) {
            return true;
        }
    }
    return false;
}

function chat_record_strike_or_mute(mysqli $conn, $uid, $reason) {
    $muteSeconds = 300;
    $stmt = @$conn->prepare("SELECT strikes, UNIX_TIMESTAMP(last_strike_at) AS last_ts FROM gt_chat_mutes WHERE user_uid = ? LIMIT 1");
    if (!$stmt) return false; // table optional (fail-open)
    $stmt->bind_param("s", $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $now = time();
    $strikes = ($row && ($now - intval($row['last_ts'])) < 120) ? intval($row['strikes']) + 1 : 1;
    if ($strikes >= 3) {
        $fullReason = "Auto-muted for 5 minutes ($reason).";
        $stmt = @$conn->prepare("INSERT INTO gt_chat_mutes (user_uid, muted_until, reason, strikes, last_strike_at)
                                 VALUES (?, FROM_UNIXTIME(?), ?, 0, NOW())
                                 ON DUPLICATE KEY UPDATE muted_until = VALUES(muted_until), reason = VALUES(reason), strikes = 0, last_strike_at = NOW()");
        if ($stmt) {
            $until = $now + $muteSeconds;
            $stmt->bind_param("sis", $uid, $until, $fullReason);
            $stmt->execute();
            $stmt->close();
        }
        return true;
    }
    $stmt = @$conn->prepare("INSERT INTO gt_chat_mutes (user_uid, muted_until, reason, strikes, last_strike_at)
                             VALUES (?, NOW(), '', ?, NOW())
                             ON DUPLICATE KEY UPDATE strikes = VALUES(strikes), last_strike_at = NOW()");
    if ($stmt) {
        $stmt->bind_param("si", $uid, $strikes);
        $stmt->execute();
        $stmt->close();
    }
    return false;
}

function chat_moderate_message(mysqli $conn, $uid, $message) {
    // 1. Check active mute
    $stmt = @$conn->prepare("SELECT UNIX_TIMESTAMP(muted_until) AS until_ts, reason FROM gt_chat_mutes WHERE user_uid = ? AND muted_until > NOW() LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $uid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $rem = max(1, intval($row['until_ts']) - time());
            respond(429, [
                "status" => "error",
                "code" => "AUTO_MUTED",
                "remaining_seconds" => $rem,
                "message" => $row['reason'] ?: "You are auto-muted for 5 minutes due to spam.",
            ]);
        }
    }

    $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', trim((string)$message));

    // 2. URL check
    if ($cleaned !== '' && chat_contains_url($cleaned)) {
        $muted = chat_record_strike_or_mute($conn, $uid, "Repeated URL sharing");
        respond($muted ? 429 : 400, [
            "status" => "error",
            "code" => $muted ? "AUTO_MUTED" : "URL_NOT_ALLOWED",
            "remaining_seconds" => $muted ? 300 : null,
            "message" => $muted
                ? "Auto-muted for 5 minutes (Repeated URL sharing)."
                : "URL is not allowed in chat (including GanaTube links).",
        ]);
    }

    // 3. Bad words check
    $normalized = preg_replace('/\s+/u', ' ', $cleaned);
    if ($normalized !== '' && chat_contains_bad_word($conn, $normalized)) {
        $muted = chat_record_strike_or_mute($conn, $uid, "Repeated inappropriate language");
        respond($muted ? 429 : 400, [
            "status" => "error",
            "code" => $muted ? "AUTO_MUTED" : "BAD_WORD",
            "remaining_seconds" => $muted ? 300 : null,
            "message" => $muted
                ? "Auto-muted for 5 minutes (Repeated inappropriate language)."
                : "Inappropriate language is not allowed in chat.",
        ]);
    }

    // 4. Repeat / flood spam check against recent messages
    $stmt = @$conn->prepare("SELECT message, UNIX_TIMESTAMP(created_at) AS ts FROM gt_chat_messages WHERE user_uid = ? AND created_at >= NOW() - INTERVAL 60 SECOND ORDER BY id DESC LIMIT 10");
    if ($stmt) {
        $stmt->bind_param("s", $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $now = time();
        $burst = 0;
        $sameCount = 0;
        $normLower = mb_strtolower($normalized);
        $immediateRepeat = false;
        while ($r = $res->fetch_assoc()) {
            $age = $now - intval($r['ts']);
            if ($age < 12) $burst++;
            $prevNorm = mb_strtolower(trim((string)($r['message'] ?? '')));
            if ($normLower !== '' && $prevNorm === $normLower) {
                $sameCount++;
                if ($age < 8) $immediateRepeat = true;
            }
        }
        $stmt->close();

        if ($burst >= 5 || $sameCount >= 2) {
            $until = $now + 300;
            $reason = "Auto-muted for 5 minutes due to repeated messages / spam.";
            $mStmt = @$conn->prepare("INSERT INTO gt_chat_mutes (user_uid, muted_until, reason, strikes, last_strike_at)
                                      VALUES (?, FROM_UNIXTIME(?), ?, 0, NOW())
                                      ON DUPLICATE KEY UPDATE muted_until = VALUES(muted_until), reason = VALUES(reason), strikes = 0");
            if ($mStmt) {
                $mStmt->bind_param("sis", $uid, $until, $reason);
                $mStmt->execute();
                $mStmt->close();
            }
            respond(429, [
                "status" => "error",
                "code" => "AUTO_MUTED",
                "remaining_seconds" => 300,
                "message" => $reason,
            ]);
        }

        if ($immediateRepeat) {
            $muted = chat_record_strike_or_mute($conn, $uid, "Repeated spam messages");
            respond($muted ? 429 : 400, [
                "status" => "error",
                "code" => $muted ? "AUTO_MUTED" : "REPEATED_SPAM",
                "remaining_seconds" => $muted ? 300 : null,
                "message" => $muted
                    ? "Auto-muted for 5 minutes (Repeated spam messages)."
                    : "Please do not repeat the same message. Repeated spam will auto-mute you.",
            ]);
        }
    }
}

function clean_text($v, $max) {
    $v = trim((string)($v ?? ''));
    if (mb_strlen($v) > $max) $v = mb_substr($v, 0, $max);
    return $v;
}

// POST actions ke liye login zaroori hai (uid + naam hona chahiye).
// Agar Authorization: Bearer <firebase-id-token> aaya hai to Google
// tokeninfo se verify karte hain; email/password users ke liye
// body me email + password_hash aata hai (user-api.php wali table
// se check karna ho to yahan apna check add kar lo).
function require_login(mysqli $conn, array $data) {
    $uid  = clean_text($data['user_uid'] ?? '', 128);
    $name = clean_text($data['user_name'] ?? '', 100);
    if ($uid === '' || $name === '') {
        respond(401, ["status" => "error", "message" => "Please sign in to chat."]);
    }
    $token = function_exists('gtGetBearerToken') ? gtGetBearerToken() : null;
    if ($token) {
        $verified = gtVerifyFirebaseToken($token);
        if (!$verified || (empty($verified['uid']) && empty($verified['email']))) {
            respond(401, ["status" => "error", "message" => "Invalid session. Please sign in again."]);
        }
    }
    return [$uid, $name];
}

function chat_is_trusted_gif_url($url) {
    if ($url === '') return false;
    $parts = @parse_url($url);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https') return false;
    $host = $parts['host'] ?? '';
    return preg_match('/^(?:media|i)\d*\.giphy\.com$|^media\d*\.tenor\.com$|^c\.tenor\.com$|^cdn\.otakugifs\.xyz$/i', $host) === 1;
}

// ── GET GIFs (?action=gifs&q=...) ────────────────────────────
if ($action === 'gifs' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $q = mb_strtolower(clean_text($_GET['q'] ?? '', 80));
    $curated = [
        ["id" => "haha1", "title" => "Haha Laughing", "tags" => "haha lol laugh funny", "url" => "https://media.giphy.com/media/10JhviFuU2gWD6/giphy.gif"],
        ["id" => "haha2", "title" => "LOL", "tags" => "haha lol funny", "url" => "https://media.giphy.com/media/ZqlvCTNHpqrio/giphy.gif"],
        ["id" => "love1", "title" => "Heart Love", "tags" => "love heart pyar", "url" => "https://media.giphy.com/media/l4pTdcifPZLpDjL1e/giphy.gif"],
        ["id" => "love2", "title" => "Sending Love", "tags" => "love cute heart", "url" => "https://media.giphy.com/media/3o7TKoWXm3okO1kgHC/giphy.gif"],
        ["id" => "dance1", "title" => "Dance Party", "tags" => "dance party music vibe", "url" => "https://media.giphy.com/media/l0MYt5jPR6QX5pnqM/giphy.gif"],
        ["id" => "dance2", "title" => "Vibing", "tags" => "dance vibe music", "url" => "https://media.giphy.com/media/GeimqsH0TLDt4tScGw/giphy.gif"],
        ["id" => "clap1", "title" => "Clapping Bravo", "tags" => "clap applause bravo", "url" => "https://media.giphy.com/media/7yOwB85TiTDhHBtu0m/giphy.gif"],
        ["id" => "fire1", "title" => "Fire Lit", "tags" => "fire lit aag", "url" => "https://media.giphy.com/media/nrXif9YExO9EI/giphy.gif"],
        ["id" => "music1", "title" => "Headphones Music", "tags" => "music song headphones vibe", "url" => "https://media.giphy.com/media/tqfS3mgQU28ko/giphy.gif"],
        ["id" => "sad1", "title" => "Sad Cry", "tags" => "sad cry emotional", "url" => "https://media.giphy.com/media/d2lcHJTG5Tscg/giphy.gif"],
        ["id" => "wow1", "title" => "Wow Mindblown", "tags" => "wow omg shocked", "url" => "https://media.giphy.com/media/26ufdipQqU2lhNA4g/giphy.gif"],
        ["id" => "hi1", "title" => "Hello Wave", "tags" => "hi hello namaste wave", "url" => "https://media.giphy.com/media/3o7abB06u9bNzA8lu8/giphy.gif"],
    ];
    if ($q !== '') {
        $filtered = array_values(array_filter($curated, function($g) use ($q) {
            return mb_strpos(mb_strtolower($g['title']), $q) !== false || mb_strpos($g['tags'], $q) !== false;
        }));
        respond(200, ["status" => "success", "gifs" => !empty($filtered) ? $filtered : $curated]);
    }
    respond(200, ["status" => "success", "gifs" => $curated]);
}

function chat_parse_reactions($raw) {
    if (!$raw) return new stdClass();
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded) || empty($decoded)) return new stdClass();
    return $decoded;
}

function chat_reaction_whitelist() {
    return ['❤️', '😂', '🔥', '👍', '😮', '😢', '🎵', '🙏'];
}

function chat_ensure_soft_delete_columns(mysqli $conn) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $marker = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_chat_softdel_v2_' . md5(__DIR__);
    if (@file_exists($marker)) return;
    $existing = [];
    $res = @$conn->query("SHOW COLUMNS FROM gt_chat_messages");
    if ($res) {
        while ($c = $res->fetch_assoc()) {
            $existing[$c['Field']] = true;
        }
    }
    $alters = [];
    if (empty($existing['is_deleted'])) $alters[] = "ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0";
    if (empty($existing['deleted_at'])) $alters[] = "ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL";
    if (empty($existing['deleted_by'])) $alters[] = "ADD COLUMN deleted_by VARCHAR(32) NULL DEFAULT NULL";
    if (empty($existing['edited_at'])) $alters[] = "ADD COLUMN edited_at DATETIME NULL DEFAULT NULL";
    if (empty($existing['reactions_json'])) $alters[] = "ADD COLUMN reactions_json TEXT NULL DEFAULT NULL";
    if (empty($existing['updated_at'])) $alters[] = "ADD COLUMN updated_at DATETIME NULL DEFAULT NULL";
    $ok = true;
    if (!empty($alters)) {
        $ok = (bool)@$conn->query("ALTER TABLE gt_chat_messages " . implode(', ', $alters));
    }
    if ($ok) {
        @file_put_contents($marker, '1');
    }
}

function chat_stable_public_id($seed) {
    $h = sprintf('%u', crc32((string)$seed . '|gtuid_salt_v1'));
    $num = 100000 + (intval($h) % 900000);
    return 'gtuid' . $num;
}

function chat_ensure_public_id_column(mysqli $conn) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $marker = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_user_pubid_v1_' . md5(__DIR__);
    if (@file_exists($marker)) return;
    $res = @$conn->query("SHOW COLUMNS FROM user_profiles LIKE 'public_id'");
    if ($res && $res->num_rows > 0) {
        @file_put_contents($marker, '1');
        return;
    }
    $ok = @$conn->query("ALTER TABLE user_profiles ADD COLUMN public_id VARCHAR(32) NULL DEFAULT NULL, ADD UNIQUE INDEX idx_user_public_id (public_id)");
    if ($ok) @file_put_contents($marker, '1');
}

function chat_ensure_hide_pic_column(mysqli $conn) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $marker = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gt_user_avatar_prefs_v2_' . md5(__DIR__);
    if (@file_exists($marker)) return;
    $ok1 = true;
    $ok2 = true;
    $res1 = @$conn->query("SHOW COLUMNS FROM user_profiles LIKE 'hide_profile_pic'");
    if (!$res1 || $res1->num_rows === 0) {
        $ok1 = (bool)@$conn->query("ALTER TABLE user_profiles ADD COLUMN hide_profile_pic TINYINT(1) NOT NULL DEFAULT 0");
    }
    $res2 = @$conn->query("SHOW COLUMNS FROM user_profiles LIKE 'custom_avatar_url'");
    if (!$res2 || $res2->num_rows === 0) {
        $ok2 = (bool)@$conn->query("ALTER TABLE user_profiles ADD COLUMN custom_avatar_url VARCHAR(500) DEFAULT NULL");
    }
    if ($ok1 && $ok2) @file_put_contents($marker, '1');
}

function chat_get_avatar_prefs_map(mysqli $conn) {
    chat_ensure_hide_pic_column($conn);
    $hidden = [];
    $custom = [];
    $res = @$conn->query("SELECT LOWER(TRIM(email)) AS em, COALESCE(hide_profile_pic, 0) AS hide_pic, custom_avatar_url
                          FROM user_profiles
                          WHERE hide_profile_pic = 1 OR (custom_avatar_url IS NOT NULL AND custom_avatar_url != '')");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $em = (string)($r['em'] ?? '');
            if ($em === '') continue;
            if ((int)($r['hide_pic'] ?? 0) === 1) {
                $hidden[$em] = true;
            } elseif (!empty($r['custom_avatar_url'])) {
                $custom[$em] = (string)$r['custom_avatar_url'];
            }
        }
    }
    return [$hidden, $custom];
}

function chat_get_or_create_public_id(mysqli $conn, $email, $fallbackSeed = '') {
    if ($email === '') return chat_stable_public_id($fallbackSeed);
    chat_ensure_public_id_column($conn);
    $st = @$conn->prepare("SELECT public_id FROM user_profiles WHERE LOWER(email) = LOWER(?) LIMIT 1");
    if ($st) {
        $st->bind_param("s", $email);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if (!empty($r['public_id'])) return (string)$r['public_id'];
    }
    $candidate = chat_stable_public_id($email);
    $up = @$conn->prepare("UPDATE user_profiles SET public_id = ? WHERE LOWER(email) = LOWER(?) AND (public_id IS NULL OR public_id = '')");
    if ($up) {
        $up->bind_param("ss", $candidate, $email);
        $up->execute();
        $up->close();
    }
    $st2 = @$conn->prepare("SELECT public_id FROM user_profiles WHERE LOWER(email) = LOWER(?) LIMIT 1");
    if ($st2) {
        $st2->bind_param("s", $email);
        $st2->execute();
        $r2 = $st2->get_result()->fetch_assoc();
        $st2->close();
        if (!empty($r2['public_id'])) return (string)$r2['public_id'];
    }
    return $candidate;
}

// ── GET public chat user profile (Cloudflare Edge cached, ZERO email leak) ──
if ($action === 'user_profile' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $idParam = clean_text($_GET['id'] ?? '', 64);
    $uid = clean_text($_GET['uid'] ?? '', 128);
    $nameQuery = clean_text($_GET['name'] ?? '', 100);
    if ($idParam === '' && $uid === '' && $nameQuery === '') respond(400, ["status" => "error", "message" => "id, uid, or name is required."]);

    // Override default no-store headers so Cloudflare Edge caches this for 10 min + 15 min SWR
    header_remove('Pragma');
    header_remove('Expires');
    header("Cache-Control: public, max-age=300, s-maxage=600, stale-while-revalidate=900");
    header("CDN-Cache-Control: public, max-age=600, stale-while-revalidate=900");
    header("Cloudflare-CDN-Cache-Control: public, max-age=600, stale-while-revalidate=900");

    if ($idParam === 'system' || $uid === 'system' || ($idParam === '' && $uid === '' && strtolower($nameQuery) === 'ganatube')) {
        respond(200, [
            "status" => "success",
            "profile" => [
                "uid" => "system",
                "public_id" => "system",
                "name" => "GanaTube",
                "avatar" => "ganatube-logo.webp",
                "is_official" => true,
                "joined_at" => "2025-01-01T00:00:00+05:30",
                "songs_played" => null,
                "now_playing" => null,
                "public_playlists" => [],
            ],
        ]);
    }

    chat_ensure_public_id_column($conn);
    chat_ensure_hide_pic_column($conn);
    $name = $nameQuery !== '' ? $nameQuery : 'User';
    $avatar = null;
    $hideProfilePic = false;
    $email = '';
    $joinedAt = null;
    $songsPlayed = 0;
    $nowPlaying = null;
    $publicPlaylists = [];
    $resolvedPublicId = ($idParam !== '' && preg_match('/^gtuid\d+$/i', $idParam)) ? strtolower($idParam) : '';

    $uRow = null;
    if ($resolvedPublicId !== '') {
        $uStmt = @$conn->prepare("SELECT email, public_id, display_name, photo_url, custom_avatar_url, COALESCE(hide_profile_pic, 0) AS hide_profile_pic, COALESCE(total_plays, 0) AS total_plays,
                                         DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                                  FROM user_profiles WHERE LOWER(public_id) = LOWER(?) LIMIT 1");
        if ($uStmt) {
            $uStmt->bind_param("s", $resolvedPublicId);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
        }
    }

    if (!$uRow && $uid !== '') {
        $mStmt = @$conn->prepare("SELECT MAX(user_name) AS user_name, MAX(user_avatar) AS user_avatar,
                                         MAX(user_email) AS user_email,
                                         DATE_FORMAT(MIN(created_at), '%Y-%m-%dT%H:%i:%s+05:30') AS first_seen
                                  FROM gt_chat_messages WHERE user_uid = ? LIMIT 1");
        if ($mStmt) {
            $mStmt->bind_param("s", $uid);
            $mStmt->execute();
            $mRow = $mStmt->get_result()->fetch_assoc();
            $mStmt->close();
            if ($mRow) {
                if (!empty($mRow['user_name'])) $name = $mRow['user_name'];
                if (!empty($mRow['user_avatar'])) $avatar = $mRow['user_avatar'];
                if (!empty($mRow['user_email'])) $email = trim((string)$mRow['user_email']);
                if (!empty($mRow['first_seen'])) $joinedAt = $mRow['first_seen'];
            }
        }
    }

    if (!$uRow && $email !== '') {
        $uStmt = @$conn->prepare("SELECT email, public_id, display_name, photo_url, custom_avatar_url, COALESCE(hide_profile_pic, 0) AS hide_profile_pic, COALESCE(total_plays, 0) AS total_plays,
                                         DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                                  FROM user_profiles WHERE LOWER(email) = LOWER(?) LIMIT 1");
        if ($uStmt) {
            $uStmt->bind_param("s", $email);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
        }
    } elseif (!$uRow && $nameQuery !== '') {
        $uStmt = @$conn->prepare("SELECT email, public_id, display_name, photo_url, custom_avatar_url, COALESCE(hide_profile_pic, 0) AS hide_profile_pic, COALESCE(total_plays, 0) AS total_plays,
                                         DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                                  FROM user_profiles WHERE LOWER(display_name) = LOWER(?) LIMIT 1");
        if ($uStmt) {
            $uStmt->bind_param("s", $nameQuery);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
        }
    }

    if ($uRow) {
        if (!empty($uRow['display_name'])) $name = $uRow['display_name'];
        $hideProfilePic = ((int)($uRow['hide_profile_pic'] ?? 0) === 1);
        $customAvatarUrl = !empty($uRow['custom_avatar_url']) ? trim((string)$uRow['custom_avatar_url']) : '';
        if ($hideProfilePic) {
            $avatar = null;
        } elseif ($customAvatarUrl !== '') {
            $avatar = $customAvatarUrl;
        } else {
            // Legacy fallback: pick latest non-Google custom avatar already sent in chat
            $lookupAvEmail = !empty($uRow['email']) ? trim((string)$uRow['email']) : $email;
            $legacyCustom = '';
            if ($lookupAvEmail !== '') {
                $avStmt = @$conn->prepare("SELECT user_avatar FROM gt_chat_messages
                                           WHERE LOWER(TRIM(user_email)) = LOWER(?)
                                             AND is_deleted = 0
                                             AND user_avatar IS NOT NULL AND user_avatar != ''
                                           ORDER BY id DESC LIMIT 1");
                if ($avStmt) {
                    $avStmt->bind_param("s", $lookupAvEmail);
                    $avStmt->execute();
                    $avRow = $avStmt->get_result()->fetch_assoc();
                    $avStmt->close();
                    $cand = trim((string)($avRow['user_avatar'] ?? ''));
                    if ($cand !== '' && preg_match('/^https?:\/\//i', $cand) === 1 && stripos($cand, 'googleusercontent.com') === false) {
                        $legacyCustom = $cand;
                    }
                }
            }
            if ($legacyCustom !== '') {
                $avatar = $legacyCustom;
            } elseif (!empty($uRow['photo_url'])) {
                $avatar = $uRow['photo_url'];
            }
        }
        if (!empty($uRow['created_at'])) $joinedAt = $uRow['created_at'];
        $songsPlayed = intval($uRow['total_plays'] ?? 0);
        $resolvedPublicId = !empty($uRow['public_id'])
            ? (string)$uRow['public_id']
            : chat_get_or_create_public_id($conn, (string)($uRow['email'] ?? $email), $uid);
        // Do not infer live "Playing" state from recent_plays/updated_at — any profile edit
        // bumps updated_at and there is no pause/stop signal, plus this response is CF-cached.
        $nowPlaying = null;
        $lookupEmail = !empty($uRow['email']) ? trim((string)$uRow['email']) : $email;
        if ($lookupEmail !== '') {
            $pStmt = @$conn->prepare("SELECT playlist_id, playlist_name, songs, COALESCE(play_count, 0) AS play_count,
                                             DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%s+05:30') AS updated_at
                                      FROM user_playlists
                                      WHERE LOWER(email) = LOWER(?) AND is_public = 1
                                      ORDER BY updated_at DESC LIMIT 30");
            if ($pStmt) {
                $pStmt->bind_param("s", $lookupEmail);
                $pStmt->execute();
                $pRes = $pStmt->get_result();
                while ($p = $pRes->fetch_assoc()) {
                    $songs = json_decode((string)($p['songs'] ?? '[]'), true);
                    if (!is_array($songs)) $songs = [];
                    $firstSong = isset($songs[0]) && is_array($songs[0]) ? $songs[0] : null;
                    $cover = $firstSong ? clean_text($firstSong['thumbnailHigh'] ?? ($firstSong['thumbnail'] ?? ''), 500) : '';
                    $publicPlaylists[] = [
                        "playlist_id" => $p['playlist_id'],
                        "name" => $p['playlist_name'],
                        "song_count" => count($songs),
                        "cover_image" => $cover !== '' ? $cover : null,
                        "play_count" => intval($p['play_count'] ?? 0),
                        "updated_at" => $p['updated_at'],
                    ];
                }
                $pStmt->close();
            }
        }
    }

    if ($resolvedPublicId === '') {
        $resolvedPublicId = chat_stable_public_id($email !== '' ? $email : ($uid !== '' ? $uid : $name));
    }

    $profileEmail = ($uRow && !empty($uRow['email'])) ? (string)$uRow['email'] : $email;
    $profileBadgeInfo = ['active_badge' => null, 'badges' => []];
    if ($profileEmail !== '' && function_exists('gt_badge_get_public_for_email')) {
        $profileBadgeInfo = gt_badge_get_public_for_email($conn, $profileEmail);
    }

    respond(200, [
        "status" => "success",
        "profile" => [
            "uid" => $resolvedPublicId,
            "public_id" => $resolvedPublicId,
            "name" => $name,
            "avatar" => $avatar,
            "hide_profile_pic" => $hideProfilePic,
            "is_official" => false,
            "joined_at" => $joinedAt,
            "songs_played" => $songsPlayed,
            "now_playing" => $nowPlaying,
            "public_playlists" => $publicPlaylists,
            "active_badge" => $profileBadgeInfo['active_badge'],
            "badges" => $profileBadgeInfo['badges'],
        ],
    ]);
}

// ── GET messages (polling: ?after_id=lastId&limit=50) ───────
if ($action === 'messages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    chat_require_not_banned($conn);
    chat_ensure_soft_delete_columns($conn);
    // User-deleted messages permanently purged from DB after 20 days
    @$conn->query("DELETE FROM gt_chat_messages WHERE is_deleted = 1 AND deleted_at IS NOT NULL AND deleted_at < NOW() - INTERVAL 20 DAY");
    // 10 days older chats permanently auto-delete (keep active rows retention)
    @$conn->query("DELETE FROM gt_chat_messages WHERE is_deleted = 0 AND created_at < NOW() - INTERVAL 10 DAY");
    $after_id = max(0, intval($_GET['after_id'] ?? 0));
    $before_id = max(0, intval($_GET['before_id'] ?? 0));
    $limit    = min(100, max(1, intval($_GET['limit'] ?? 50)));

    $badgeMap = function_exists('gt_badge_get_active_map') ? gt_badge_get_active_map($conn) : [];
    [$hiddenAvatarEmails, $customAvatarsByEmail] = chat_get_avatar_prefs_map($conn);

    if ($before_id > 0) {
        $stmt = $conn->prepare("SELECT id, user_uid, user_name, user_avatar, user_email, message,
                                       reply_to_id, reply_to_name, reply_to_message,
                                       song_video_id, song_title, song_channel, song_thumbnail, song_duration, gif_url,
                                       reactions_json,
                                       DATE_FORMAT(edited_at, '%Y-%m-%dT%H:%i:%s+05:30') AS edited_at,
                                       DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                                FROM (SELECT * FROM gt_chat_messages WHERE id < ? AND is_deleted = 0 ORDER BY id DESC LIMIT ?) older
                                ORDER BY id ASC");
        $stmt->bind_param("ii", $before_id, $limit);
    } elseif ($after_id > 0) {
        $stmt = $conn->prepare("SELECT id, user_uid, user_name, user_avatar, user_email, message,
                                       reply_to_id, reply_to_name, reply_to_message,
                                       song_video_id, song_title, song_channel, song_thumbnail, song_duration, gif_url,
                                       reactions_json,
                                       DATE_FORMAT(edited_at, '%Y-%m-%dT%H:%i:%s+05:30') AS edited_at,
                                       DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                                FROM gt_chat_messages WHERE id > ? AND is_deleted = 0 ORDER BY id ASC LIMIT ?");
        $stmt->bind_param("ii", $after_id, $limit);
    } else {
        $stmt = $conn->prepare("SELECT id, user_uid, user_name, user_avatar, user_email, message,
                                       reply_to_id, reply_to_name, reply_to_message,
                                       song_video_id, song_title, song_channel, song_thumbnail, song_duration, gif_url,
                                       reactions_json,
                                       DATE_FORMAT(edited_at, '%Y-%m-%dT%H:%i:%s+05:30') AS edited_at,
                                       DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                                FROM (SELECT * FROM gt_chat_messages WHERE is_deleted = 0 ORDER BY id DESC LIMIT ?) recent
                                ORDER BY id ASC");
        $stmt->bind_param("i", $limit);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $messages = [];
    while ($row = $res->fetch_assoc()) {
        $row['id'] = intval($row['id']);
        $row['reply_to_id'] = $row['reply_to_id'] !== null ? intval($row['reply_to_id']) : null;
        $row['song_duration'] = $row['song_duration'] !== null ? intval($row['song_duration']) : null;
        $row['reactions'] = chat_parse_reactions($row['reactions_json'] ?? null);
        $emLower = strtolower(trim((string)($row['user_email'] ?? '')));
        if ($emLower !== '' && isset($hiddenAvatarEmails[$emLower])) {
            $row['user_avatar'] = null;
        } elseif ($emLower !== '' && isset($customAvatarsByEmail[$emLower])) {
            $row['user_avatar'] = $customAvatarsByEmail[$emLower];
        }
        $row['user_badge'] = ($emLower !== '' && isset($badgeMap[$emLower])) ? $badgeMap[$emLower] : null;
        unset($row['reactions_json']);
        unset($row['user_email']);
        $messages[] = $row;
    }
    $stmt->close();

    // Live uid => activeBadge snapshot for all active chat participants (ZERO emails exposed)
    $activeBadgesByUid = [];
    if (!empty($badgeMap)) {
        $bUidRes = @$conn->query("SELECT user_uid, LOWER(TRIM(user_email)) AS em
                                  FROM gt_chat_messages
                                  WHERE is_deleted = 0 AND user_email IS NOT NULL AND user_email != ''
                                  GROUP BY user_uid, LOWER(TRIM(user_email))
                                  ORDER BY MAX(id) DESC
                                  LIMIT 500");
        if ($bUidRes) {
            while ($bu = $bUidRes->fetch_assoc()) {
                $bEm = (string)($bu['em'] ?? '');
                $bUid = (string)($bu['user_uid'] ?? '');
                if ($bUid !== '' && $bEm !== '' && isset($badgeMap[$bEm])) {
                    $activeBadgesByUid[$bUid] = $badgeMap[$bEm];
                }
            }
        }
    }

    $deletedIds = [];
    $dRes = @$conn->query("SELECT id FROM gt_chat_messages WHERE is_deleted = 1 AND deleted_at >= NOW() - INTERVAL 2 DAY ORDER BY deleted_at DESC LIMIT 200");
    if ($dRes) {
        while ($dRow = $dRes->fetch_assoc()) {
            $deletedIds[] = intval($dRow['id']);
        }
    }

    $updatedMessages = [];
    $uRes = @$conn->query("SELECT id, message, reactions_json, DATE_FORMAT(edited_at, '%Y-%m-%dT%H:%i:%s+05:30') AS edited_at
                           FROM gt_chat_messages
                           WHERE is_deleted = 0 AND updated_at IS NOT NULL AND updated_at >= NOW() - INTERVAL 2 MINUTE
                           ORDER BY updated_at DESC LIMIT 100");
    if ($uRes) {
        while ($uRow = $uRes->fetch_assoc()) {
            $updatedMessages[] = [
                "id" => intval($uRow['id']),
                "message" => $uRow['message'],
                "edited_at" => $uRow['edited_at'],
                "reactions" => chat_parse_reactions($uRow['reactions_json'] ?? null),
            ];
        }
    }

    $checkUid = clean_text($_GET['uid'] ?? '', 128);
    $myMute = ["muted" => false];
    if ($checkUid !== '') {
        $mStmt = @$conn->prepare("SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), muted_until)) AS remaining_seconds, reason
                                  FROM gt_chat_mutes WHERE user_uid = ? AND muted_until > NOW() LIMIT 1");
        if ($mStmt) {
            $mStmt->bind_param("s", $checkUid);
            $mStmt->execute();
            $mRow = $mStmt->get_result()->fetch_assoc();
            $mStmt->close();
            if ($mRow) {
                $myMute = [
                    "muted" => true,
                    "remaining_seconds" => intval($mRow['remaining_seconds']),
                    "reason" => $mRow['reason'] ?: "Muted",
                ];
            }
        }
    }

    respond(200, [
        "status" => "success",
        "messages" => $messages,
        "deleted_ids" => $deletedIds,
        "updated_messages" => $updatedMessages,
        "active_badges" => !empty($activeBadgesByUid) ? $activeBadgesByUid : new stdClass(),
        "has_more" => count($messages) >= $limit,
        "mod_profile" => chat_get_mod_profile($conn),
        "chat_theme" => chat_get_theme($conn),
        "bad_words_override" => chat_get_keyword_overrides($conn),
        "my_mute" => $myMute,
    ]);
}

// ── POST send message / reply / song-share ───────────────────
if ($action === 'messages' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    [$uid, $name] = require_login($conn, $data);
    chat_require_not_banned($conn, $uid);
    chat_require_guidelines($data);

    $avatar   = clean_text($data['user_avatar'] ?? '', 500);
    $email    = clean_text($data['user_email'] ?? '', 191);
    if ($email !== '') {
        chat_ensure_hide_pic_column($conn);
        $hpStmt = @$conn->prepare("SELECT hide_profile_pic, custom_avatar_url FROM user_profiles WHERE LOWER(email) = LOWER(?) LIMIT 1");
        if ($hpStmt) {
            $hpStmt->bind_param("s", $email);
            $hpStmt->execute();
            $hpRow = $hpStmt->get_result()->fetch_assoc();
            $hpStmt->close();
            if ($hpRow && (int)($hpRow['hide_profile_pic'] ?? 0) === 1) {
                $avatar = '';
            } elseif ($hpRow && !empty($hpRow['custom_avatar_url'])) {
                $avatar = clean_text((string)$hpRow['custom_avatar_url'], 500);
            }
        }
    }
    $message  = clean_text($data['message'] ?? '', 500);
    $song     = is_array($data['song'] ?? null) ? $data['song'] : null;
    $replyTo  = intval($data['reply_to_id'] ?? 0);

    $songVideoId = $song ? clean_text($song['videoId'] ?? '', 32) : '';
    $rawGifUrl   = clean_text($data['gif_url'] ?? '', 500);
    $gifUrl      = ($rawGifUrl !== '' && chat_is_trusted_gif_url($rawGifUrl)) ? $rawGifUrl : null;
    if ($rawGifUrl !== '' && $gifUrl === null) {
        respond(400, ["status" => "error", "code" => "URL_NOT_ALLOWED", "message" => "Only GIFs from the built-in GIF picker are allowed."]);
    }
    if ($message === '' && $songVideoId === '' && $gifUrl === null) {
        respond(400, ["status" => "error", "message" => "A message, song, or GIF is required."]);
    }
    chat_moderate_message($conn, $uid, $message);

    // Reply quote snapshot (parent delete ho jaye tab bhi quote dikhega)
    $replyToName = null;
    $replySnippet = null;
    if ($replyTo > 0) {
        $stmt = $conn->prepare("SELECT user_name, message, song_title FROM gt_chat_messages WHERE id = ? AND is_deleted = 0");
        $stmt->bind_param("i", $replyTo);
        $stmt->execute();
        $parent = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($parent) {
            $replyToName = $parent['user_name'];
            $replySnippet = $parent['message'] !== null && $parent['message'] !== ''
                ? clean_text($parent['message'], 255)
                : (!empty($parent['song_title']) ? ('🎵 ' . clean_text($parent['song_title'], 250)) : '🎞️ GIF');
        } else {
            $replyTo = 0;
        }
    }

    $msgVal      = $message !== '' ? $message : null;
    $songIdVal   = $songVideoId !== '' ? $songVideoId : null;
    $songTitle   = $song ? clean_text($song['title'] ?? '', 300) : null;
    $songChannel = $song ? clean_text($song['channelTitle'] ?? '', 200) : null;
    $songThumb   = $song ? clean_text($song['thumbnail'] ?? '', 500) : null;
    $songDur     = $song ? intval($song['duration'] ?? 0) : null;
    $stmt = $conn->prepare("INSERT INTO gt_chat_messages
        (user_uid, user_name, user_avatar, user_email, message, reply_to_id, reply_to_name, reply_to_message,
         song_video_id, song_title, song_channel, song_thumbnail, song_duration, gif_url)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $replyIdVal = $replyTo > 0 ? $replyTo : null;
    $stmt->bind_param("sssssissssssis",
        $uid, $name, $avatar, $email,
        $msgVal,
        $replyIdVal, $replyToName, $replySnippet,
        $songIdVal,
        $songTitle, $songChannel, $songThumb, $songDur, $gifUrl
    );
    if (!$stmt->execute()) {
        respond(500, ["status" => "error", "message" => "Could not save your message."]);
    }
    $newId = $conn->insert_id;
    $stmt->close();

    $stmt = $conn->prepare("SELECT id, user_uid, user_name, user_avatar, message,
                                   reply_to_id, reply_to_name, reply_to_message,
                                   song_video_id, song_title, song_channel, song_thumbnail, song_duration, gif_url,
                                   DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                            FROM gt_chat_messages WHERE id = ?");
    $stmt->bind_param("i", $newId);
    $stmt->execute();
    $saved = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $saved['id'] = intval($saved['id']);
    $saved['reply_to_id'] = $saved['reply_to_id'] !== null ? intval($saved['reply_to_id']) : null;
    $saved['song_duration'] = $saved['song_duration'] !== null ? intval($saved['song_duration']) : null;
    $senderEmLower = strtolower(trim($email));
    $senderBadgeMap = function_exists('gt_badge_get_active_map') ? gt_badge_get_active_map($conn) : [];
    $saved['user_badge'] = ($senderEmLower !== '' && isset($senderBadgeMap[$senderEmLower])) ? $senderBadgeMap[$senderEmLower] : null;

    respond(200, ["status" => "success", "message" => $saved]);
}

if ($action === 'automod_mute' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_not_banned($conn);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    $secs = max(60, min(3600, intval($data['remaining_seconds'] ?? 300)));
    $reason = clean_text($data['reason'] ?? 'Auto-muted by GTMod', 255);
    if ($uid === '') respond(400, ["status" => "error", "message" => "user_uid required."]);
    $until = time() + $secs;
    $stmt = @$conn->prepare("INSERT INTO gt_chat_mutes (user_uid, muted_until, reason, strikes, last_strike_at)
                             VALUES (?, FROM_UNIXTIME(?), ?, 0, NOW())
                             ON DUPLICATE KEY UPDATE muted_until = VALUES(muted_until), reason = VALUES(reason), strikes = 0");
    if ($stmt) { $stmt->bind_param("sis", $uid, $until, $reason); $stmt->execute(); $stmt->close(); }
    respond(200, ["status" => "success"]);
}

// ── POST delete own message (5-min window, soft-delete, purged after 20 days) ────
if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_ensure_soft_delete_columns($conn);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    $id = intval($data['id'] ?? 0);
    if ($uid === '') respond(401, ["status" => "error", "message" => "Please sign in to delete messages."]);
    chat_require_not_banned($conn, $uid);
    if ($id <= 0) respond(400, ["status" => "error", "message" => "Invalid message ID."]);

    $stmt = $conn->prepare("SELECT id, user_uid, is_deleted, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec FROM gt_chat_messages WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || intval($row['is_deleted']) === 1) {
        respond(404, ["status" => "error", "message" => "Message not found or already deleted."]);
    }
    if ($row['user_uid'] === 'system' || $row['user_uid'] !== $uid) {
        respond(403, ["status" => "error", "message" => "You can only delete your own messages."]);
    }
    if (intval($row['age_sec']) > 300) {
        respond(403, ["status" => "error", "message" => "Messages can only be deleted within 5 minutes of sending."]);
    }

    $uStmt = $conn->prepare("UPDATE gt_chat_messages SET is_deleted = 1, deleted_at = NOW(), deleted_by = 'user' WHERE id = ? AND user_uid = ? AND is_deleted = 0");
    $uStmt->bind_param("is", $id, $uid);
    $uStmt->execute();
    $uStmt->close();

    respond(200, ["status" => "success", "id" => $id, "purge_after_days" => 20]);
}

// ── POST edit own message (5-min window + AutoMod) ───────────
if ($action === 'edit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_ensure_soft_delete_columns($conn);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    $id = intval($data['id'] ?? 0);
    $message = clean_text($data['message'] ?? '', 500);
    if ($uid === '') respond(401, ["status" => "error", "message" => "Please sign in to edit messages."]);
    chat_require_not_banned($conn, $uid);
    if ($id <= 0) respond(400, ["status" => "error", "message" => "Invalid message ID."]);
    if ($message === '') respond(400, ["status" => "error", "message" => "Message cannot be empty."]);
    chat_moderate_message($conn, $uid, $message);

    $stmt = $conn->prepare("SELECT id, user_uid, is_deleted, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec FROM gt_chat_messages WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || intval($row['is_deleted']) === 1) {
        respond(404, ["status" => "error", "message" => "Message not found or deleted."]);
    }
    if ($row['user_uid'] === 'system' || $row['user_uid'] !== $uid) {
        respond(403, ["status" => "error", "message" => "You can only edit your own messages."]);
    }
    if (intval($row['age_sec']) > 300) {
        respond(403, ["status" => "error", "message" => "Messages can only be edited within 5 minutes of sending."]);
    }

    $uStmt = $conn->prepare("UPDATE gt_chat_messages SET message = ?, edited_at = NOW(), updated_at = NOW() WHERE id = ? AND user_uid = ? AND is_deleted = 0");
    $uStmt->bind_param("sis", $message, $id, $uid);
    $uStmt->execute();
    $uStmt->close();

    respond(200, ["status" => "success", "id" => $id, "message" => $message, "edited_at" => date('c')]);
}

// ── POST toggle reaction on a message ────────────────────────
if ($action === 'react' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_ensure_soft_delete_columns($conn);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    $id = intval($data['id'] ?? 0);
    $emoji = trim((string)($data['emoji'] ?? ''));
    if ($uid === '') respond(401, ["status" => "error", "message" => "Please sign in to react."]);
    chat_require_not_banned($conn, $uid);
    if ($id <= 0) respond(400, ["status" => "error", "message" => "Invalid message ID."]);
    if (!in_array($emoji, chat_reaction_whitelist(), true)) {
        respond(400, ["status" => "error", "message" => "Unsupported reaction emoji."]);
    }

    $stmt = $conn->prepare("SELECT id, is_deleted, reactions_json FROM gt_chat_messages WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || intval($row['is_deleted']) === 1) {
        respond(404, ["status" => "error", "message" => "Message not found or deleted."]);
    }
    $reactions = json_decode((string)($row['reactions_json'] ?? ''), true);
    if (!is_array($reactions)) $reactions = [];
    $curr = isset($reactions[$emoji]) && is_array($reactions[$emoji]) ? array_values(array_map('strval', $reactions[$emoji])) : [];
    if (in_array($uid, $curr, true)) {
        $curr = array_values(array_filter($curr, function($u) use ($uid) { return $u !== $uid; }));
        if (!empty($curr)) $reactions[$emoji] = $curr;
        else unset($reactions[$emoji]);
    } else {
        $curr[] = $uid;
        if (count($curr) > 1000) $curr = array_slice($curr, -1000);
        $reactions[$emoji] = $curr;
    }
    $json = !empty($reactions) ? json_encode($reactions, JSON_UNESCAPED_UNICODE) : null;
    $uStmt = $conn->prepare("UPDATE gt_chat_messages SET reactions_json = ?, updated_at = NOW() WHERE id = ? AND is_deleted = 0");
    $uStmt->bind_param("si", $json, $id);
    $uStmt->execute();
    $uStmt->close();

    respond(200, ["status" => "success", "id" => $id, "reactions" => !empty($reactions) ? $reactions : new stdClass()]);
}

// ── Admin: Chat Manage Overview ──────────────────────────────
if ($action === 'admin_overview' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    chat_require_admin($conn, $data);
    chat_ensure_soft_delete_columns($conn);
    $messages = [];
    $res = $conn->query("SELECT id, user_uid, user_name, user_avatar, user_email, message, song_title, gif_url,
                                is_deleted, deleted_by,
                                DATE_FORMAT(deleted_at, '%Y-%m-%dT%H:%i:%s+05:30') AS deleted_at,
                                DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                         FROM gt_chat_messages ORDER BY id DESC LIMIT 100");
    if ($res) { while ($r = $res->fetch_assoc()) { $r['id'] = intval($r['id']); $r['is_deleted'] = intval($r['is_deleted'] ?? 0); $messages[] = $r; } }

    $mutes = [];
    $mRes = @$conn->query("SELECT user_uid, DATE_FORMAT(muted_until, '%Y-%m-%dT%H:%i:%sZ') AS muted_until,
                                  GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), muted_until)) AS remaining_seconds,
                                  reason, strikes
                           FROM gt_chat_mutes WHERE muted_until > NOW() ORDER BY muted_until DESC");
    if ($mRes) { while ($r = $mRes->fetch_assoc()) { $r['remaining_seconds'] = intval($r['remaining_seconds']); $mutes[] = $r; } }

    $bans = [];
    $bRes = @$conn->query("SELECT id, ip_address, user_uid, reason, DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') AS created_at
                           FROM gt_chat_bans ORDER BY id DESC LIMIT 100");
    if ($bRes) { while ($r = $bRes->fetch_assoc()) { $r['id'] = intval($r['id']); $bans[] = $r; } }

    $participants = [];
    $pRes = $conn->query("SELECT user_uid, MAX(user_name) AS user_name, MAX(user_avatar) AS user_avatar,
                                 MAX(user_email) AS user_email, COUNT(*) AS message_count,
                                 DATE_FORMAT(MAX(created_at), '%Y-%m-%dT%H:%i:%sZ') AS last_message_at
                          FROM gt_chat_messages WHERE user_uid != 'system'
                          GROUP BY user_uid ORDER BY MAX(created_at) DESC LIMIT 60");
    if ($pRes) { while ($r = $pRes->fetch_assoc()) { $r['message_count'] = intval($r['message_count']); $participants[] = $r; } }

    respond(200, [
        "status" => "success",
        "mod_profile" => chat_get_mod_profile($conn),
        "chat_theme" => chat_get_theme($conn),
        "bad_words_override" => chat_get_keyword_overrides($conn),
        "messages" => $messages,
        "mutes" => $mutes,
        "bans" => $bans,
        "participants" => $participants,
    ]);
}

if ($action === 'admin_mod_profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $name = clean_text($data['name'] ?? 'GTMod', 50);
    if ($name === '') $name = 'GTMod';
    $avatar = clean_text($data['avatar'] ?? '', 500);
    $avatarVal = $avatar !== '' ? $avatar : null;
    chat_upsert_setting($conn, 'mod_name', $name);
    chat_upsert_setting($conn, 'mod_avatar', $avatarVal);
    respond(200, ["status" => "success", "mod_profile" => ["name" => $name, "avatar" => $avatarVal]]);
}

if ($action === 'admin_theme' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $reset = !empty($data['reset']);
    if ($reset) {
        $nextTheme = [
            "bg_image" => null,
            "bg_opacity" => 35,
            "bg_color" => null,
            "me_bubble_color" => null,
            "others_bubble_color" => null,
            "light_bg_opacity" => 25,
            "light_bg_color" => null,
            "light_me_bubble_color" => null,
            "light_others_bubble_color" => null,
        ];
    } else {
        [$imgOk, $bgImage, $imgErr] = chat_normalize_bg_image($data['bg_image'] ?? ($data['bgImage'] ?? ''));
        if (!$imgOk) respond(400, ["status" => "error", "message" => $imgErr]);
        [$bgOk, $bgColor, $bgErr] = chat_normalize_hex_color($data['bg_color'] ?? ($data['bgColor'] ?? ''));
        if (!$bgOk) respond(400, ["status" => "error", "message" => $bgErr]);
        [$meOk, $meColor, $meErr] = chat_normalize_hex_color($data['me_bubble_color'] ?? ($data['myBubbleColor'] ?? ''));
        if (!$meOk) respond(400, ["status" => "error", "message" => $meErr]);
        [$othOk, $othColor, $othErr] = chat_normalize_hex_color($data['others_bubble_color'] ?? ($data['otherBubbleColor'] ?? ''));
        if (!$othOk) respond(400, ["status" => "error", "message" => $othErr]);
        [$lBgOk, $lBgColor, $lBgErr] = chat_normalize_hex_color($data['light_bg_color'] ?? ($data['lightBgColor'] ?? ''));
        if (!$lBgOk) respond(400, ["status" => "error", "message" => $lBgErr]);
        [$lMeOk, $lMeColor, $lMeErr] = chat_normalize_hex_color($data['light_me_bubble_color'] ?? ($data['lightMyBubbleColor'] ?? ''));
        if (!$lMeOk) respond(400, ["status" => "error", "message" => $lMeErr]);
        [$lOthOk, $lOthColor, $lOthErr] = chat_normalize_hex_color($data['light_others_bubble_color'] ?? ($data['lightOtherBubbleColor'] ?? ''));
        if (!$lOthOk) respond(400, ["status" => "error", "message" => $lOthErr]);
        $nextTheme = [
            "bg_image" => $bgImage,
            "bg_opacity" => chat_normalize_opacity($data['bg_opacity'] ?? ($data['bgOpacity'] ?? 35), 35),
            "bg_color" => $bgColor,
            "me_bubble_color" => $meColor,
            "others_bubble_color" => $othColor,
            "light_bg_opacity" => chat_normalize_opacity($data['light_bg_opacity'] ?? ($data['lightBgOpacity'] ?? 25), 25),
            "light_bg_color" => $lBgColor,
            "light_me_bubble_color" => $lMeColor,
            "light_others_bubble_color" => $lOthColor,
        ];
    }
    chat_upsert_setting($conn, 'chat_bg_image', $nextTheme['bg_image']);
    chat_upsert_setting($conn, 'chat_bg_opacity', strval($nextTheme['bg_opacity']));
    chat_upsert_setting($conn, 'chat_bg_color', $nextTheme['bg_color']);
    chat_upsert_setting($conn, 'chat_me_bubble_color', $nextTheme['me_bubble_color']);
    chat_upsert_setting($conn, 'chat_others_bubble_color', $nextTheme['others_bubble_color']);
    chat_upsert_setting($conn, 'chat_light_bg_opacity', strval($nextTheme['light_bg_opacity']));
    chat_upsert_setting($conn, 'chat_light_bg_color', $nextTheme['light_bg_color']);
    chat_upsert_setting($conn, 'chat_light_me_bubble_color', $nextTheme['light_me_bubble_color']);
    chat_upsert_setting($conn, 'chat_light_others_bubble_color', $nextTheme['light_others_bubble_color']);
    chat_write_theme_cache($nextTheme);
    respond(200, ["status" => "success", "chat_theme" => $nextTheme]);
}

if ($action === 'admin_upload_bg' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $rawDataUrl = trim((string)($data['image_data'] ?? ''));
    if (!preg_match('/^data:image\/(png|jpeg|jpg|webp|gif);base64,([A-Za-z0-9+\/=]+)$/i', $rawDataUrl, $m)) {
        respond(400, ["status" => "error", "message" => "Invalid image format. Allowed: PNG, JPG, WebP, GIF."]);
    }
    $binary = base64_decode($m[2], true);
    if ($binary === false || strlen($binary) === 0 || strlen($binary) > 3 * 1024 * 1024) {
        respond(400, ["status" => "error", "message" => "Image must be smaller than 3 MB."]);
    }
    $info = @getimagesizefromstring($binary);
    if (!$info || empty($info['mime'])) {
        respond(400, ["status" => "error", "message" => "Uploaded file is not a valid image."]);
    }
    $mime = strtolower($info['mime']);
    $extMap = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    if (!isset($extMap[$mime])) {
        respond(400, ["status" => "error", "message" => "Unsupported image type."]);
    }

    $uploadDir = __DIR__ . '/uploads/';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
        respond(500, ["status" => "error", "message" => "Could not create uploads directory."]);
    }

    $savedFile = null;
    if ($mime !== 'image/gif' && function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
        $img = @imagecreatefromstring($binary);
        if ($img) {
            $w = imagesx($img);
            $h = imagesy($img);
            $maxW = 1600;
            if ($w > $maxW) {
                $nw = $maxW;
                $nh = max(1, intval(round($h * ($maxW / $w))));
                $resized = imagecreatetruecolor($nw, $nh);
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                $trans = imagecolorallocatealpha($resized, 255, 255, 255, 127);
                imagefilledrectangle($resized, 0, 0, $nw, $nh, $trans);
                imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($img);
                $img = $resized;
            } else {
                imagealphablending($img, false);
                imagesavealpha($img, true);
            }
            $candidate = 'chat_bg_' . bin2hex(random_bytes(8)) . '.webp';
            if (@imagewebp($img, $uploadDir . $candidate, 82)) {
                $savedFile = $candidate;
            }
            imagedestroy($img);
        }
    }

    if (!$savedFile) {
        $savedFile = 'chat_bg_' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
        if (@file_put_contents($uploadDir . $savedFile, $binary) === false) {
            respond(500, ["status" => "error", "message" => "Failed to save uploaded background image."]);
        }
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $protocol = $isHttps ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'manageads.ganatube.in';
    respond(200, ["status" => "success", "url" => $protocol . $host . '/uploads/' . $savedFile]);
}

if ($action === 'admin_delete_messages' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $ids = array_values(array_filter(array_map('intval', is_array($data['ids'] ?? null) ? $data['ids'] : []), function($n) { return $n > 0; }));
    if (empty($ids)) respond(400, ["status" => "error", "message" => "No message IDs provided."]);
    $in = implode(',', $ids);
    $conn->query("DELETE FROM gt_chat_messages WHERE id IN ($in)");
    respond(200, ["status" => "success", "deleted_count" => $conn->affected_rows]);
}

if ($action === 'admin_mute' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    $mins = max(1, min(43200, intval($data['duration_minutes'] ?? 15)));
    $reason = clean_text($data['reason'] ?? "Muted by moderator for {$mins}m", 255);
    if ($uid === '') respond(400, ["status" => "error", "message" => "user_uid is required."]);
    $until = time() + ($mins * 60);
    $stmt = @$conn->prepare("INSERT INTO gt_chat_mutes (user_uid, muted_until, reason, strikes, last_strike_at)
                             VALUES (?, FROM_UNIXTIME(?), ?, 0, NOW())
                             ON DUPLICATE KEY UPDATE muted_until = VALUES(muted_until), reason = VALUES(reason), strikes = 0");
    if ($stmt) {
        $stmt->bind_param("sis", $uid, $until, $reason);
        $stmt->execute();
        $stmt->close();
    }
    respond(200, ["status" => "success", "message" => "User muted."]);
}

if ($action === 'admin_unmute' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    if ($uid === '') respond(400, ["status" => "error", "message" => "user_uid is required."]);
    $stmt = @$conn->prepare("DELETE FROM gt_chat_mutes WHERE user_uid = ?");
    if ($stmt) { $stmt->bind_param("s", $uid); $stmt->execute(); $stmt->close(); }
    respond(200, ["status" => "success", "message" => "User unmuted."]);
}

if ($action === 'admin_ban' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $ip = clean_text($data['ip_address'] ?? '', 45);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    $reason = clean_text($data['reason'] ?? 'Banned by moderator', 255);
    if ($ip === '' && $uid === '') respond(400, ["status" => "error", "message" => "IP address or user_uid is required."]);
    $ipVal = $ip !== '' ? $ip : null;
    $uidVal = $uid !== '' ? $uid : null;
    $stmt = @$conn->prepare("INSERT INTO gt_chat_bans (ip_address, user_uid, reason) VALUES (?, ?, ?)");
    if ($stmt) { $stmt->bind_param("sss", $ipVal, $uidVal, $reason); $stmt->execute(); $stmt->close(); }
    respond(200, ["status" => "success", "message" => "User/IP banned."]);
}

if ($action === 'admin_unban' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $id = intval($data['id'] ?? 0);
    $ip = clean_text($data['ip_address'] ?? '', 45);
    $uid = clean_text($data['user_uid'] ?? '', 128);
    if ($id > 0) {
        $stmt = @$conn->prepare("DELETE FROM gt_chat_bans WHERE id = ?");
        if ($stmt) { $stmt->bind_param("i", $id); $stmt->execute(); $stmt->close(); }
    } elseif ($ip !== '') {
        $stmt = @$conn->prepare("DELETE FROM gt_chat_bans WHERE ip_address = ?");
        if ($stmt) { $stmt->bind_param("s", $ip); $stmt->execute(); $stmt->close(); }
    } elseif ($uid !== '') {
        $stmt = @$conn->prepare("DELETE FROM gt_chat_bans WHERE user_uid = ?");
        if ($stmt) { $stmt->bind_param("s", $uid); $stmt->execute(); $stmt->close(); }
    }
    respond(200, ["status" => "success", "message" => "Unbanned."]);
}

if ($action === 'admin_keywords_add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $cat = in_array($data['category'] ?? '', ['hindi_roman', 'hindi_devanagari', 'english'], true) ? $data['category'] : 'hindi_roman';
    $raw = is_array($data['keywords'] ?? null) ? implode(',', $data['keywords']) : (string)($data['keywords'] ?? '');
    $parts = array_values(array_unique(array_filter(array_map(function($w) { return clean_text($w, 120); }, preg_split('/[,\n]+/', $raw)))));
    if (empty($parts)) respond(400, ["status" => "error", "message" => "Enter at least one keyword."]);
    foreach ($parts as $kw) {
        $stmt = @$conn->prepare("INSERT INTO gt_chat_keywords (keyword, category, action) VALUES (?, ?, 'block')
                                 ON DUPLICATE KEY UPDATE action = 'block'");
        if ($stmt) { $stmt->bind_param("ss", $kw, $cat); $stmt->execute(); $stmt->close(); }
    }
    respond(200, ["status" => "success", "bad_words_override" => chat_get_keyword_overrides($conn)]);
}

if ($action === 'admin_keywords_remove' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    chat_require_admin($conn, $data);
    $kw = clean_text($data['keyword'] ?? '', 120);
    $cat = in_array($data['category'] ?? '', ['hindi_roman', 'hindi_devanagari', 'english'], true) ? $data['category'] : 'hindi_roman';
    $isDefault = !empty($data['is_default']);
    if ($kw === '') respond(400, ["status" => "error", "message" => "Keyword is required."]);
    if ($isDefault) {
        $stmt = @$conn->prepare("INSERT INTO gt_chat_keywords (keyword, category, action) VALUES (?, ?, 'allow')
                                 ON DUPLICATE KEY UPDATE action = 'allow'");
        if ($stmt) { $stmt->bind_param("ss", $kw, $cat); $stmt->execute(); $stmt->close(); }
    } else {
        $stmt = @$conn->prepare("DELETE FROM gt_chat_keywords WHERE keyword = ? AND category = ?");
        if ($stmt) { $stmt->bind_param("ss", $kw, $cat); $stmt->execute(); $stmt->close(); }
    }
    respond(200, ["status" => "success", "bad_words_override" => chat_get_keyword_overrides($conn)]);
}

respond(404, ["status" => "error", "message" => "Action not found"]);
?>
