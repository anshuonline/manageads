<?php
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header("Location: index.php");
    exit;
}

require_once __DIR__ . "/config.php";

// Set Indian Timezone globally for PHP and MySQL
date_default_timezone_set('Asia/Kolkata');
$conn->query("SET time_zone = '+05:30'");

if ($conn->connect_error) {
    die("Database connection failed.");
}

$message = "";
$message_type = "success"; // 'success' or 'error'

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (isset($_POST['logout'])) {
        session_destroy();
        header("Location: index.php");
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete_feedback') {
        $id = intval($_POST['feedback_id']);
        $stmt = $conn->prepare("DELETE FROM user_feedback WHERE id = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            $message = "Feedback deleted successfully.";
            $message_type = "success";
        } else {
            $message = "Error deleting feedback.";
            $message_type = "error";
        }
    }
}

// Identify current page / view
$page = $_GET['page'] ?? '';
$is_feedback_page = $page === 'feedback';
$is_overview_page = !$is_feedback_page;

// Feature Requests stats (for Overview)
$total_feature_requests = 0;
$pending_feature_requests = 0;
$frStatRes = @$conn->query("SELECT COUNT(*) as total, SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) as pending FROM feature_requests");
if ($frStatRes && $row = $frStatRes->fetch_assoc()) {
    $total_feature_requests = (int)$row['total'];
    $pending_feature_requests = (int)($row['pending'] ?? 0);
}

// Feedback data & stats
$feedbacks = [];
$avg_rating = 0;
$total_feedbacks = 0;
$feedbackStatRes = $conn->query("SELECT COUNT(*) as total, AVG(rating) as avg_rating FROM user_feedback");
if ($feedbackStatRes && $row = $feedbackStatRes->fetch_assoc()) {
    $total_feedbacks = (int)$row['total'];
    $avg_rating = $row['avg_rating'] !== null ? round((float)$row['avg_rating'], 1) : 0;
}

// Feedback Pagination & Filters
$feedback_page = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$feedback_limit = 12;
$filter_rating = isset($_GET['rating']) && $_GET['rating'] !== '' ? (int)$_GET['rating'] : 0;
$feedback_search = isset($_GET['q']) ? trim($_GET['q']) : '';

$feedback_where = [];
if ($filter_rating >= 1 && $filter_rating <= 5) {
    $feedback_where[] = "rating = " . $filter_rating;
}
if (!empty($feedback_search)) {
    $esc_search = $conn->real_escape_string($feedback_search);
    $feedback_where[] = "(user_name LIKE '%$esc_search%' OR suggestion LIKE '%$esc_search%' OR location LIKE '%$esc_search%')";
}
$feedback_where_sql = !empty($feedback_where) ? (" WHERE " . implode(" AND ", $feedback_where)) : "";

$filtered_feedbacks_count = $total_feedbacks;
if (!empty($feedback_where_sql)) {
    $fCountRes = $conn->query("SELECT COUNT(*) as cnt FROM user_feedback" . $feedback_where_sql);
    if ($fCountRes && $fcRow = $fCountRes->fetch_assoc()) {
        $filtered_feedbacks_count = (int)$fcRow['cnt'];
    }
}

$feedback_total_pages = $filtered_feedbacks_count > 0 ? ceil($filtered_feedbacks_count / $feedback_limit) : 1;
if ($feedback_page > $feedback_total_pages) $feedback_page = $feedback_total_pages;
$feedback_offset = ($feedback_page - 1) * $feedback_limit;

if ($is_feedback_page && $filtered_feedbacks_count > 0) {
    $feedbackResult = $conn->query("SELECT * FROM user_feedback" . $feedback_where_sql . " ORDER BY created_at DESC LIMIT $feedback_limit OFFSET $feedback_offset");
    if ($feedbackResult) {
        while($row = $feedbackResult->fetch_assoc()) {
            $feedbacks[] = $row;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-black">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ManageAds — Admin Control Center</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                        mono: ['"JetBrains Mono"', 'monospace']
                    },
                    colors: {
                        amoled: '#000000',
                        surface: '#0a0a10',
                        'surface-card': '#101018',
                        'surface-hover': '#161622',
                        brand: {
                            purple: '#a855f7',
                            pink: '#ec4899',
                            violet: '#8b5cf6'
                        }
                    }
                }
            }
        }
    </script>
    <style>
        /* AMOLED Base Styles */
        body {
            background-color: #000000;
            color: #ffffff;
            font-family: 'Plus Jakarta Sans', sans-serif;
            overflow-x: hidden;
        }

        /* Custom Scrollbar */
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-track {
            background: #000000;
        }
        ::-webkit-scrollbar-thumb {
            background: rgba(168, 85, 247, 0.25);
            border-radius: 9999px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: rgba(236, 72, 153, 0.5);
        }

        /* Gradient Accents */
        .gradient-brand-text {
            background: linear-gradient(135deg, #c084fc 0%, #ec4899 50%, #f43f5e 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .btn-gradient-brand {
            background: linear-gradient(135deg, #9333ea 0%, #ec4899 100%);
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
            overflow: hidden;
        }
        .btn-gradient-brand:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 25px -5px rgba(236, 72, 153, 0.35), 0 8px 10px -6px rgba(147, 51, 234, 0.3);
            filter: brightness(1.08);
        }

        /* Card Surfaces */
        .amoled-card {
            background: #0b0b12;
            border: 1px solid rgba(255, 255, 255, 0.07);
            box-shadow: 0 4px 20px -2px rgba(0, 0, 0, 0.85);
        }
        .amoled-card:hover {
            border-color: rgba(168, 85, 247, 0.2);
        }

        /* Dropdown Transitions */
        .menu-dropdown-content {
            transition: max-height 0.3s cubic-bezier(0.4, 0, 0.2, 1), opacity 0.25s ease;
            overflow: hidden;
        }
        .menu-dropdown-content.collapsed {
            max-height: 0 !important;
            opacity: 0;
            pointer-events: none;
        }
        .menu-dropdown-content.expanded {
            max-height: 500px;
            opacity: 1;
        }

        .chevron-icon {
            transition: transform 0.25s ease;
        }
        .chevron-rotated {
            transform: rotate(180deg);
        }

        /* Drag & Drop Upload Zone */
        .upload-zone {
            border: 2px dashed rgba(168, 85, 247, 0.35);
            background: linear-gradient(180deg, rgba(168, 85, 247, 0.03) 0%, rgba(236, 72, 153, 0.03) 100%);
            transition: all 0.2s ease;
        }
        .upload-zone:hover {
            border-color: #ec4899;
            background: linear-gradient(180deg, rgba(168, 85, 247, 0.08) 0%, rgba(236, 72, 153, 0.08) 100%);
        }

        /* Print Media Styles */
        @media print {
            body, html { background: #ffffff !important; color: #000000 !important; }
            aside, header, .no-print, .print-hidden { display: none !important; }
            main { padding: 0 !important; margin: 0 !important; width: 100% !important; }
            .amoled-card { background: #ffffff !important; border: 1px solid #e5e7eb !important; color: #000000 !important; box-shadow: none !important; }
            table { width: 100% !important; border-collapse: collapse !important; color: #000000 !important; }
            th, td { border: 1px solid #d1d5db !important; color: #000000 !important; padding: 10px 8px !important; }
            th { background-color: #f3f4f6 !important; }
            .text-white, .text-gray-400, .text-gray-300, .gradient-brand-text { color: #000000 !important; -webkit-text-fill-color: initial !important; }
        }
    </style>
</head>
<body class="h-full bg-black text-white flex flex-col antialiased selection:bg-purple-500 selection:text-white">

    <!-- Subtle Background Ambient Glows -->
    <div class="fixed top-0 left-1/4 w-[36rem] h-[36rem] bg-purple-600/10 rounded-full blur-[140px] pointer-events-none -z-10"></div>
    <div class="fixed bottom-0 right-1/4 w-[36rem] h-[36rem] bg-pink-600/10 rounded-full blur-[140px] pointer-events-none -z-10"></div>

    <div class="flex h-full overflow-hidden">
        
        <!-- Mobile Sidebar Backdrop Overlay -->
        <div id="sidebarBackdrop" onclick="toggleMobileSidebar()" class="fixed inset-0 bg-black/80 backdrop-blur-sm z-40 hidden md:hidden"></div>

        <!-- ======================================================== -->
        <!-- SIDEBAR NAVIGATION WITH MULTI-DROPDOWNS                   -->
        <!-- ======================================================== -->
        <aside id="mainSidebar" class="fixed md:static inset-y-0 left-0 z-50 w-72 bg-[#050508] border-r border-white/[0.08] flex flex-col transition-transform duration-300 transform -translate-x-full md:translate-x-0 h-full select-none">
            
            <!-- Brand / Logo Header -->
            <div class="p-5 border-b border-white/[0.08] flex items-center justify-between">
                <a href="dashboard.php" class="flex items-center gap-3.5 group">
                    <div class="w-11 h-11 rounded-xl bg-gradient-to-tr from-purple-600 to-pink-500 flex items-center justify-center shadow-lg shadow-purple-600/30 group-hover:scale-105 transition-transform">
                        <i class="fas fa-bullhorn text-white text-lg"></i>
                    </div>
                    <div>
                        <div class="text-lg font-extrabold tracking-tight flex items-center gap-1">
                            <span class="text-white">Manage</span><span class="gradient-brand-text font-black">Ads</span>
                        </div>
                        <span class="text-[10px] text-gray-500 font-mono tracking-widest uppercase">Admin Pro v3.0</span>
                    </div>
                </a>
                <button onclick="toggleMobileSidebar()" class="md:hidden text-gray-400 hover:text-white p-2">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>

            <!-- Quick Filter in Sidebar -->
            <div class="px-4 pt-4 pb-2">
                <div class="relative">
                    <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-xs"></i>
                    <input type="text" id="sidebarMenuSearch" placeholder="Quick find menu..." oninput="filterSidebarMenus(this.value)" class="w-full bg-white/[0.04] border border-white/[0.08] rounded-xl pl-9 pr-3 py-2 text-xs text-white placeholder-gray-500 focus:outline-none focus:border-purple-500/60 focus:ring-1 focus:ring-purple-500/30 transition">
                </div>
            </div>

            <!-- Scrollable Menus Container -->
            <nav class="flex-1 overflow-y-auto px-3 py-3 space-y-1.5" id="sidebarNav">

                <!-- 1. Overview -->
                <div class="sidebar-item">
                    <a href="dashboard.php" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl text-sm font-medium transition-all <?php echo $is_overview_page ? 'bg-gradient-to-r from-purple-600/20 to-pink-600/20 text-white border border-purple-500/30 shadow-sm' : 'text-gray-400 hover:text-white hover:bg-white/[0.04]'; ?>">
                        <div class="flex items-center gap-3">
                            <div class="w-7 h-7 rounded-lg bg-purple-500/10 border border-purple-500/20 flex items-center justify-center text-purple-400">
                                <i class="fas fa-gauge-high text-xs"></i>
                            </div>
                            <span>Overview Dashboard</span>
                        </div>
                        <span class="text-[10px] bg-white/10 px-2 py-0.5 rounded-full text-gray-300 font-mono">Live</span>
                    </a>
                </div>

                <!-- ==================================================== -->
                <!-- USER FEEDBACK & REVIEWS                              -->
                <!-- ==================================================== -->
                <div class="sidebar-group pt-2">
                    <button type="button" onclick="toggleDropdown('dropdown-feedback')" class="w-full flex items-center justify-between px-3.5 py-2.5 rounded-xl text-xs font-semibold uppercase tracking-wider text-gray-400 hover:text-white hover:bg-white/[0.03] transition-colors group">
                        <div class="flex items-center gap-2.5">
                            <i class="fas fa-comment-dots text-violet-400 text-sm"></i>
                            <span>User Feedback</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-violet-500/20 text-violet-300 border border-violet-500/30 font-mono"><?php echo $avg_rating; ?>★</span>
                            <i class="fas fa-chevron-down text-[10px] text-gray-500 chevron-icon" id="chevron-dropdown-feedback"></i>
                        </div>
                    </button>
                    
                    <div id="dropdown-feedback" class="menu-dropdown-content space-y-1 pl-3 mt-1 expanded">
                        <a href="?page=feedback" class="flex items-center gap-2.5 px-3 py-2 rounded-lg text-xs font-medium transition-all <?php echo $is_feedback_page ? 'bg-violet-600/25 text-white border border-violet-500/40 shadow-sm' : 'text-gray-400 hover:text-white hover:bg-white/[0.03]'; ?>">
                            <i class="fas fa-star text-violet-400 text-[11px]"></i>
                            <span>Reviews & Suggestions</span>
                        </a>
                        <a href="fea-req.php" class="flex items-center gap-2.5 px-3 py-2 rounded-lg text-xs font-medium transition-all text-gray-400 hover:text-white hover:bg-white/[0.03]">
                            <i class="fas fa-lightbulb text-amber-400 text-[11px]"></i>
                            <span>Feature Requests</span>
                        </a>
                    </div>
                </div>

            </nav>

            <!-- Bottom Quick Status & Logout Area -->
            <div class="p-4 border-t border-white/[0.08] bg-black/40 space-y-3">
                <div class="flex items-center justify-between text-xs px-2 py-1.5 rounded-lg bg-white/[0.03] border border-white/[0.05]">
                    <div class="flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                        <span class="text-gray-400">MySQL Server</span>
                    </div>
                    <span class="font-mono text-emerald-400 text-[10px]">Connected</span>
                </div>

                <div class="flex gap-2">
                    <a href="https://ganatube.in" target="_blank" class="flex-1 py-2 px-3 rounded-xl bg-white/[0.05] hover:bg-white/[0.1] text-xs font-semibold text-gray-300 hover:text-white border border-white/[0.08] transition flex items-center justify-center gap-2">
                        <i class="fas fa-arrow-up-right-from-square text-[10px]"></i>
                        <span>Live Site</span>
                    </a>
                    <form method="POST" class="inline">
                        <button type="submit" name="logout" title="Sign out" class="py-2 px-3 rounded-xl bg-red-500/10 hover:bg-red-500/20 text-xs font-semibold text-red-400 border border-red-500/20 transition flex items-center justify-center">
                            <i class="fas fa-power-off"></i>
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <!-- ======================================================== -->
        <!-- MAIN CONTENT VIEWPORT                                    -->
        <!-- ======================================================== -->
        <div class="flex-1 flex flex-col h-full overflow-hidden bg-black">
            
            <!-- Sticky Top Header -->
            <header class="h-16 border-b border-white/[0.08] bg-[#07070b]/80 backdrop-blur-xl px-6 flex items-center justify-between shrink-0 z-30">
                
                <div class="flex items-center gap-4">
                    <!-- Mobile Hamburger Button -->
                    <button onclick="toggleMobileSidebar()" class="md:hidden text-gray-400 hover:text-white p-2 -ml-2 rounded-lg hover:bg-white/5 transition">
                        <i class="fas fa-bars text-lg"></i>
                    </button>

                    <!-- Breadcrumbs -->
                    <div class="flex items-center gap-2 text-xs font-medium text-gray-400">
                        <a href="dashboard.php" class="hover:text-purple-400 transition flex items-center gap-1.5">
                            <i class="fas fa-home text-[11px]"></i>
                            <span>ManageAds</span>
                        </a>
                        <span class="text-gray-600">/</span>
                        <?php if($is_feedback_page): ?>
                            <span class="text-white font-semibold">User Feedback & Ratings</span>
                        <?php else: ?>
                            <span class="text-white font-semibold">Overview</span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Right Header Actions -->
                <div class="flex items-center gap-3.5">
                    <!-- Live IST Clock -->
                    <div class="hidden lg:flex items-center gap-2 px-3 py-1.5 rounded-lg bg-white/[0.03] border border-white/[0.06] text-xs font-mono text-gray-400">
                        <i class="far fa-clock text-purple-400"></i>
                        <span id="liveClockIST">IST --:--:--</span>
                    </div>

                    <!-- Quick Refresh -->
                    <button onclick="window.location.reload()" title="Refresh page" class="p-2 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-gray-400 hover:text-white border border-white/[0.06] transition">
                        <i class="fas fa-rotate text-xs"></i>
                    </button>

                    <!-- User Pill -->
                    <div class="flex items-center gap-2.5 pl-2 border-l border-white/[0.08]">
                        <div class="w-8 h-8 rounded-full bg-gradient-to-r from-purple-500 to-pink-500 flex items-center justify-center text-xs font-bold text-white shadow-md">
                            A
                        </div>
                        <div class="hidden sm:block text-left leading-tight">
                            <div class="text-xs font-semibold text-white">Super Admin</div>
                            <div class="text-[10px] text-gray-500 font-mono">root@manageads</div>
                        </div>
                    </div>
                </div>
            </header>

            <!-- Main Scrollable Body Area -->
            <main class="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8">

                <!-- Dynamic Alert / Toast Notification -->
                <?php if($message): ?>
                    <div class="mb-6 p-4 rounded-2xl border flex items-center justify-between backdrop-blur-xl animate-fade-in <?php echo $message_type === 'success' ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-300' : 'bg-rose-500/10 border-rose-500/30 text-rose-300'; ?>">
                        <div class="flex items-center gap-3 text-sm">
                            <div class="w-8 h-8 rounded-xl flex items-center justify-center <?php echo $message_type === 'success' ? 'bg-emerald-500/20 text-emerald-400' : 'bg-rose-500/20 text-rose-400'; ?>">
                                <i class="fas <?php echo $message_type === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?>"></i>
                            </div>
                            <span class="font-medium"><?php echo htmlspecialchars($message); ?></span>
                        </div>
                        <button onclick="this.parentElement.remove()" class="text-gray-400 hover:text-white text-sm p-1">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                <?php endif; ?>

                <!-- ==================================================== -->
                <!-- VIEW 1: EXECUTIVE OVERVIEW DASHBOARD                 -->
                <!-- ==================================================== -->
                <?php if($is_overview_page): ?>
                    <div class="max-w-7xl mx-auto space-y-8">
                        
                        <!-- Welcome Hero -->
                        <div class="amoled-card p-8 rounded-3xl relative overflow-hidden">
                            <div class="relative z-10 max-w-2xl">
                                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-purple-500/10 border border-purple-500/30 text-purple-300 text-xs font-semibold mb-4">
                                    <i class="fas fa-shield-halved text-[10px]"></i>
                                    <span>ManageAds System Control</span>
                                </div>
                                <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-white mb-3">
                                    Welcome back, <span class="gradient-brand-text">Admin</span>
                                </h1>
                                <p class="text-gray-400 text-sm sm:text-base leading-relaxed">
                                    Review user ratings, suggestions, and community feature requests from one unified AMOLED dashboard.
                                </p>
                            </div>
                        </div>

                        <!-- KPI Summary Grid -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            
                            <!-- Card 1: Feedback Rating -->
                            <div class="amoled-card p-6 rounded-2xl">
                                <div class="flex items-center justify-between mb-4">
                                    <span class="text-xs font-semibold text-gray-400 uppercase tracking-wider">User Rating & Reviews</span>
                                    <div class="w-10 h-10 rounded-xl bg-pink-500/10 border border-pink-500/20 flex items-center justify-center text-pink-400">
                                        <i class="fas fa-star"></i>
                                    </div>
                                </div>
                                <div class="flex items-baseline gap-2">
                                    <span class="text-3xl font-extrabold text-white"><?php echo $avg_rating; ?></span>
                                    <span class="text-xs text-yellow-400">/ 5.0</span>
                                    <span class="text-xs text-gray-500 font-mono">(<?php echo $total_feedbacks; ?> submissions)</span>
                                </div>
                                <div class="mt-4 pt-4 border-t border-white/[0.05] flex items-center justify-between text-xs">
                                    <a href="?page=feedback" class="text-pink-400 hover:text-pink-300 transition flex items-center gap-1 font-medium">
                                        <span>View Reviews & Suggestions</span>
                                        <i class="fas fa-chevron-right text-[10px]"></i>
                                    </a>
                                    <span class="text-gray-400 font-mono">Community</span>
                                </div>
                            </div>

                            <!-- Card 2: Feature Requests -->
                            <div class="amoled-card p-6 rounded-2xl">
                                <div class="flex items-center justify-between mb-4">
                                    <span class="text-xs font-semibold text-gray-400 uppercase tracking-wider">Feature Requests</span>
                                    <div class="w-10 h-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400">
                                        <i class="fas fa-lightbulb"></i>
                                    </div>
                                </div>
                                <div class="flex items-baseline gap-2">
                                    <span class="text-3xl font-extrabold text-white"><?php echo $total_feature_requests; ?></span>
                                    <?php if($pending_feature_requests > 0): ?>
                                        <span class="text-xs px-2 py-0.5 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 font-medium">
                                            <?php echo $pending_feature_requests; ?> Pending
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="mt-4 pt-4 border-t border-white/[0.05] flex items-center justify-between text-xs">
                                    <a href="fea-req.php" class="text-amber-400 hover:text-amber-300 transition flex items-center gap-1 font-medium">
                                        <span>Manage Feature Requests</span>
                                        <i class="fas fa-chevron-right text-[10px]"></i>
                                    </a>
                                    <span class="text-gray-400 font-mono">Ideas</span>
                                </div>
                            </div>

                        </div>

                        <!-- Quick Navigation Hub -->
                        <div class="amoled-card p-6 sm:p-7 rounded-3xl space-y-4">
                            <h2 class="text-lg font-bold text-white mb-2">Quick Actions</h2>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <a href="?page=feedback" class="flex items-center justify-between p-4 rounded-xl bg-white/[0.02] hover:bg-white/[0.05] border border-white/[0.06] hover:border-violet-500/30 transition group">
                                    <div class="flex items-center gap-3">
                                        <div class="w-9 h-9 rounded-lg bg-violet-500/10 border border-violet-500/20 flex items-center justify-center text-violet-400">
                                            <i class="fas fa-star text-xs"></i>
                                        </div>
                                        <div>
                                            <div class="text-xs font-bold text-white group-hover:text-violet-300 transition">Reviews & Suggestions</div>
                                            <div class="text-[10px] text-gray-500">Read ratings and user feedback</div>
                                        </div>
                                    </div>
                                    <i class="fas fa-arrow-right text-xs text-gray-600 group-hover:text-white transition"></i>
                                </a>

                                <a href="fea-req.php" class="flex items-center justify-between p-4 rounded-xl bg-white/[0.02] hover:bg-white/[0.05] border border-white/[0.06] hover:border-amber-500/30 transition group">
                                    <div class="flex items-center gap-3">
                                        <div class="w-9 h-9 rounded-lg bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400">
                                            <i class="fas fa-lightbulb text-xs"></i>
                                        </div>
                                        <div>
                                            <div class="text-xs font-bold text-white group-hover:text-amber-300 transition">Feature Requests</div>
                                            <div class="text-[10px] text-gray-500">Review & prioritize user ideas</div>
                                        </div>
                                    </div>
                                    <i class="fas fa-arrow-right text-xs text-gray-600 group-hover:text-white transition"></i>
                                </a>
                            </div>
                        </div>

                    </div>

                <!-- ==================================================== -->
                <!-- VIEW 6: USER FEEDBACK & REVIEWS                      -->
                <!-- ==================================================== -->
                <?php elseif($is_feedback_page): ?>
                    <div class="max-w-7xl mx-auto space-y-6">
                        
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                            <div>
                                <h1 class="text-2xl sm:text-3xl font-extrabold text-white">
                                    User <span class="gradient-brand-text">Feedback</span>
                                </h1>
                                <p class="text-xs sm:text-sm text-gray-400 mt-1">Review feedback, bug reports, and suggestions submitted by users.</p>
                            </div>
                            <div class="flex items-center gap-4 bg-white/[0.03] px-5 py-2.5 rounded-2xl border border-white/[0.08]">
                                <div>
                                    <div class="text-[10px] text-gray-400 uppercase font-mono">Average Rating</div>
                                    <div class="text-lg font-extrabold text-yellow-400 flex items-center gap-1 font-mono">
                                        <i class="fas fa-star text-xs"></i> <?php echo $avg_rating; ?> / 5.0
                                    </div>
                                </div>
                                <div class="w-px h-8 bg-white/10"></div>
                                <div>
                                    <div class="text-[10px] text-gray-400 uppercase font-mono">Submissions</div>
                                    <div class="text-lg font-extrabold text-white font-mono"><?php echo $total_feedbacks; ?></div>
                                </div>
                            </div>
                        </div>

                        <!-- Filter & Search Bar -->
                        <div class="bg-white/[0.02] p-3 rounded-2xl border border-white/[0.06]">
                            <form method="GET" class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                                <input type="hidden" name="page" value="feedback">
                                
                                <div class="relative flex-1">
                                    <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-xs"></i>
                                    <input type="text" name="q" value="<?php echo htmlspecialchars($feedback_search); ?>" placeholder="Search by name, location, or feedback content..." class="w-full bg-white/[0.04] border border-white/[0.08] rounded-xl pl-9 pr-3 py-2 text-xs text-white placeholder-gray-500 focus:outline-none focus:border-white/30 transition">
                                </div>

                                <div class="flex items-center gap-2">
                                    <select name="rating" class="bg-black border border-white/[0.08] rounded-xl px-3 py-2 text-xs text-gray-300 focus:outline-none focus:border-white/30 transition cursor-pointer">
                                        <option value="" <?php echo $filter_rating === 0 ? 'selected' : ''; ?>>All Star Ratings</option>
                                        <option value="5" <?php echo $filter_rating === 5 ? 'selected' : ''; ?>>5 Stars ★★★★★</option>
                                        <option value="4" <?php echo $filter_rating === 4 ? 'selected' : ''; ?>>4 Stars ★★★★</option>
                                        <option value="3" <?php echo $filter_rating === 3 ? 'selected' : ''; ?>>3 Stars ★★★</option>
                                        <option value="2" <?php echo $filter_rating === 2 ? 'selected' : ''; ?>>2 Stars ★★</option>
                                        <option value="1" <?php echo $filter_rating === 1 ? 'selected' : ''; ?>>1 Star ★</option>
                                    </select>

                                    <button type="submit" class="px-4 py-2 rounded-xl bg-white text-black font-semibold text-xs hover:bg-gray-200 transition">
                                        Filter
                                    </button>
                                    <?php if(!empty($feedback_search) || $filter_rating > 0): ?>
                                        <a href="?page=feedback" class="px-3 py-2 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-gray-400 hover:text-white border border-white/[0.08] text-xs transition text-center">
                                            Clear
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </form>
                        </div>

                        <!-- Feedback Cards Grid -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <?php if(count($feedbacks) === 0): ?>
                                <div class="md:col-span-2 amoled-card p-12 text-center rounded-3xl text-gray-500 font-medium">
                                    <i class="far fa-comments text-3xl mb-2 block opacity-40"></i>
                                    No user feedback submitted yet.
                                </div>
                            <?php else: ?>
                                <?php foreach($feedbacks as $f): ?>
                                    <div class="amoled-card p-5 sm:p-6 rounded-3xl relative flex flex-col justify-between group">
                                        <div>
                                            <div class="flex items-start justify-between mb-3">
                                                <div>
                                                    <div class="font-bold text-white text-sm"><?php echo htmlspecialchars($f['user_name'] ?? 'Anonymous Guest'); ?></div>
                                                    <div class="text-[10px] text-gray-500 font-mono mt-0.5">
                                                        <i class="fas fa-location-dot text-red-500 mr-1"></i><?php echo htmlspecialchars($f['location'] ?? 'India'); ?> · <?php echo date('M d, Y h:i A', strtotime($f['created_at'])); ?>
                                                    </div>
                                                </div>
                                                <div class="text-yellow-400 text-xs flex gap-0.5">
                                                    <?php for($i=1; $i<=5; $i++): ?>
                                                        <i class="fa-star <?php echo $i <= $f['rating'] ? 'fas' : 'far opacity-30'; ?>"></i>
                                                    <?php endfor; ?>
                                                </div>
                                            </div>

                                            <p class="text-xs text-gray-300 leading-relaxed bg-white/[0.02] p-3.5 rounded-2xl border border-white/[0.04]">
                                                <?php echo nl2br(htmlspecialchars($f['suggestion'])); ?>
                                            </p>
                                        </div>

                                        <div class="mt-4 pt-3 border-t border-white/[0.05] flex justify-end">
                                            <form method="POST" onsubmit="return confirm('Delete this feedback entry?');">
                                                <input type="hidden" name="action" value="delete_feedback">
                                                <input type="hidden" name="feedback_id" value="<?php echo $f['id']; ?>">
                                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-400 border border-red-500/20 text-xs font-semibold transition flex items-center gap-1.5">
                                                    <i class="fas fa-trash-alt text-[10px]"></i>
                                                    <span>Delete</span>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <!-- Pagination Bar -->
                        <?php if($feedback_total_pages > 1): ?>
                            <?php
                                $fb_params = ['page' => 'feedback'];
                                if ($filter_rating > 0) $fb_params['rating'] = $filter_rating;
                                if (!empty($feedback_search)) $fb_params['q'] = $feedback_search;
                                
                                $buildFbPageUrl = function($pageNum) use ($fb_params) {
                                    $p = $fb_params;
                                    $p['p'] = $pageNum;
                                    return '?' . http_build_query($p);
                                };
                            ?>
                            <div class="amoled-card p-4 rounded-2xl flex flex-col sm:flex-row items-center justify-between gap-4 border border-white/[0.06] text-xs">
                                <div class="text-gray-400 font-mono">
                                    Showing <span class="text-white font-semibold"><?php echo ($feedback_offset + 1); ?></span> to 
                                    <span class="text-white font-semibold"><?php echo min($feedback_offset + count($feedbacks), $filtered_feedbacks_count); ?></span> of 
                                    <span class="text-white font-semibold"><?php echo $filtered_feedbacks_count; ?></span> feedbacks 
                                    (Page <span class="text-white font-semibold"><?php echo $feedback_page; ?></span> of <span class="text-white font-semibold"><?php echo $feedback_total_pages; ?></span>)
                                </div>

                                <div class="flex items-center gap-1.5 flex-wrap justify-center">
                                    <!-- Prev Button -->
                                    <?php if($feedback_page > 1): ?>
                                        <a href="<?php echo $buildFbPageUrl($feedback_page - 1); ?>" class="px-3 py-1.5 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-white border border-white/[0.08] transition flex items-center gap-1 font-medium">
                                            <i class="fas fa-chevron-left text-[10px]"></i>
                                            <span>Prev</span>
                                        </a>
                                    <?php else: ?>
                                        <span class="px-3 py-1.5 rounded-xl bg-white/[0.02] text-gray-600 border border-white/[0.04] cursor-not-allowed flex items-center gap-1 font-medium">
                                            <i class="fas fa-chevron-left text-[10px]"></i>
                                            <span>Prev</span>
                                        </span>
                                    <?php endif; ?>

                                    <!-- Page Number Buttons -->
                                    <?php
                                        $start_p = max(1, $feedback_page - 2);
                                        $end_p = min($feedback_total_pages, $feedback_page + 2);
                                        if ($start_p > 1) {
                                            echo '<a href="' . $buildFbPageUrl(1) . '" class="w-8 h-8 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-gray-300 border border-white/[0.08] transition flex items-center justify-center font-mono font-medium">1</a>';
                                            if ($start_p > 2) {
                                                echo '<span class="text-gray-600 px-1">...</span>';
                                            }
                                        }

                                        for($p = $start_p; $p <= $end_p; $p++):
                                            $is_curr = ($p === $feedback_page);
                                    ?>
                                        <?php if($is_curr): ?>
                                            <span class="w-8 h-8 rounded-xl bg-white text-black font-mono font-bold flex items-center justify-center shadow-sm">
                                                <?php echo $p; ?>
                                            </span>
                                        <?php else: ?>
                                            <a href="<?php echo $buildFbPageUrl($p); ?>" class="w-8 h-8 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-gray-300 border border-white/[0.08] transition flex items-center justify-center font-mono font-medium">
                                                <?php echo $p; ?>
                                            </a>
                                        <?php endif; ?>
                                    <?php endfor; ?>

                                    <?php
                                        if ($end_p < $feedback_total_pages) {
                                            if ($end_p < $feedback_total_pages - 1) {
                                                echo '<span class="text-gray-600 px-1">...</span>';
                                            }
                                            echo '<a href="' . $buildFbPageUrl($feedback_total_pages) . '" class="w-8 h-8 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-gray-300 border border-white/[0.08] transition flex items-center justify-center font-mono font-medium">' . $feedback_total_pages . '</a>';
                                        }
                                    ?>

                                    <!-- Next Button -->
                                    <?php if($feedback_page < $feedback_total_pages): ?>
                                        <a href="<?php echo $buildFbPageUrl($feedback_page + 1); ?>" class="px-3 py-1.5 rounded-xl bg-white/[0.04] hover:bg-white/[0.08] text-white border border-white/[0.08] transition flex items-center gap-1 font-medium">
                                            <span>Next</span>
                                            <i class="fas fa-chevron-right text-[10px]"></i>
                                        </a>
                                    <?php else: ?>
                                        <span class="px-3 py-1.5 rounded-xl bg-white/[0.02] text-gray-600 border border-white/[0.04] cursor-not-allowed flex items-center gap-1 font-medium">
                                            <span>Next</span>
                                            <i class="fas fa-chevron-right text-[10px]"></i>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                    </div>

                <?php endif; ?>

            </main>
        </div>

    </div>

    <!-- Client-side Interactive Scripts -->
    <script>
        // Collapsible Dropdowns State Handler
        function toggleDropdown(id) {
            const content = document.getElementById(id);
            const chevron = document.getElementById('chevron-' + id);
            
            if (!content) return;
            
            const isCollapsed = content.classList.contains('collapsed');
            if (isCollapsed) {
                content.classList.remove('collapsed');
                content.classList.add('expanded');
                if (chevron) chevron.classList.add('chevron-rotated');
                localStorage.setItem('dropdown_' + id, 'open');
            } else {
                content.classList.remove('expanded');
                content.classList.add('collapsed');
                if (chevron) chevron.classList.remove('chevron-rotated');
                localStorage.setItem('dropdown_' + id, 'closed');
            }
        }

        // Restore Dropdown State from LocalStorage
        document.addEventListener('DOMContentLoaded', () => {
            const dropdowns = ['dropdown-feedback'];
            dropdowns.forEach(id => {
                const content = document.getElementById(id);
                const chevron = document.getElementById('chevron-' + id);
                if (!content) return;

                // Check if currently active page is within this dropdown
                if (content.classList.contains('expanded')) {
                    if (chevron) chevron.classList.add('chevron-rotated');
                    return;
                }

                const savedState = localStorage.getItem('dropdown_' + id);
                if (savedState === 'open') {
                    content.classList.remove('collapsed');
                    content.classList.add('expanded');
                    if (chevron) chevron.classList.add('chevron-rotated');
                }
            });

            // Live IST Clock
            function updateClock() {
                const clockEl = document.getElementById('liveClockIST');
                if (!clockEl) return;
                const now = new Date();
                // Format in Asia/Kolkata
                const timeStr = now.toLocaleTimeString('en-US', { timeZone: 'Asia/Kolkata', hour12: true });
                clockEl.textContent = 'IST ' + timeStr;
            }
            setInterval(updateClock, 1000);
            updateClock();
        });

        // Mobile Sidebar Drawer Toggle
        function toggleMobileSidebar() {
            const sidebar = document.getElementById('mainSidebar');
            const backdrop = document.getElementById('sidebarBackdrop');
            if (!sidebar || !backdrop) return;

            const isOpen = !sidebar.classList.contains('-translate-x-full');
            if (isOpen) {
                sidebar.classList.add('-translate-x-full');
                backdrop.classList.add('hidden');
            } else {
                sidebar.classList.remove('-translate-x-full');
                backdrop.classList.remove('hidden');
            }
        }

        // Search Filter for Sidebar Menu Items
        function filterSidebarMenus(query) {
            query = query.toLowerCase().trim();
            const groups = document.querySelectorAll('.sidebar-group, .sidebar-item');
            groups.forEach(group => {
                const text = group.textContent.toLowerCase();
                if (!query || text.includes(query)) {
                    group.style.display = '';
                    // Expand dropdown if matches
                    const dropdown = group.querySelector('.menu-dropdown-content');
                    if (dropdown && query) {
                        dropdown.classList.remove('collapsed');
                        dropdown.classList.add('expanded');
                    }
                } else {
                    group.style.display = 'none';
                }
            });
        }
    </script>
</body>
</html>
<?php $conn->close(); ?>
