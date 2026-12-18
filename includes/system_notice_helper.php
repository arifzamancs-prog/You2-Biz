<?php
/*
 * System notices from the Super Admin.
 *   login: shown on the login page to everyone who opens it.
 *   admin: shown to each company admin once, on the dashboard after logging in.
 * A notice may have a date range (From / To, either optional): it shows only on those days.
 * Where ranges overlap, one notice of each kind is visible at a time.
 * A notice has text, a photo and / or a YouTube video (photo, then video, then text).
 */

function system_notice_audiences()
{
    return [
        // Before login: the login page, for everyone. After login: company admins only.
        'login' => 'Before Login',
        'admin' => 'After Login',
    ];
}

function ensure_system_notice_table($conn)
{
    static $ready = false;
    if ($ready) return true;
    $ready = (bool)mysqli_query($conn, "CREATE TABLE IF NOT EXISTS system_notices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        audience ENUM('login','admin') NOT NULL,
        title VARCHAR(180) NOT NULL,
        message TEXT NOT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        show_from DATE NULL,
        show_to DATE NULL,
        published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_system_notices_audience (audience, status, published_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $range = $ready ? mysqli_query($conn, "SHOW COLUMNS FROM system_notices LIKE 'show_from'") : false;
    if ($range && mysqli_num_rows($range) === 0) {
        mysqli_query($conn, 'ALTER TABLE system_notices ADD COLUMN show_from DATE NULL AFTER status, ADD COLUMN show_to DATE NULL AFTER show_from');
    }
    $photo = $ready ? mysqli_query($conn, "SHOW COLUMNS FROM system_notices LIKE 'image_path'") : false;
    if ($photo && mysqli_num_rows($photo) === 0) {
        mysqli_query($conn, 'ALTER TABLE system_notices ADD COLUMN image_path VARCHAR(255) NULL AFTER message');
    }
    $video = $ready ? mysqli_query($conn, "SHOW COLUMNS FROM system_notices LIKE 'video_url'") : false;
    if ($video && mysqli_num_rows($video) === 0) {
        mysqli_query($conn, 'ALTER TABLE system_notices ADD COLUMN video_url VARCHAR(255) NULL AFTER image_path');
    }
    return $ready;
}

// Notice photos live in uploads/system_notices (public: the login page shows them).
function system_notice_upload_dir()
{
    return dirname(__DIR__) . '/uploads/system_notices';
}

function system_notice_image_url($image_path)
{
    $file = basename((string)$image_path);
    return $file !== '' ? app_path('uploads/system_notices/' . rawurlencode($file)) : '';
}

// Saves an uploaded JPG / PNG / GIF / WEBP (up to 5 MB) and returns its file name;
// '' when no file was chosen, or '' with $error set when the file cannot be used.
function system_notice_save_image($upload, &$error = '')
{
    $error = '';
    if (empty($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if ((int)$upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
        $error = 'The photo could not be uploaded. Please try a smaller file.';
        return '';
    }
    if ((int)$upload['size'] > 5 * 1024 * 1024) {
        $error = 'The photo must be 5 MB or smaller.';
        return '';
    }
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    $info = @getimagesize($upload['tmp_name']);
    if (!$info || !isset($types[$info[2]])) {
        $error = 'Use a JPG, PNG, GIF or WEBP photo.';
        return '';
    }
    $dir = system_notice_upload_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        $error = 'The photo folder could not be created.';
        return '';
    }
    $name = 'notice_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $types[$info[2]];
    if (!move_uploaded_file($upload['tmp_name'], $dir . '/' . $name)) {
        $error = 'The photo could not be saved.';
        return '';
    }
    return $name;
}

function system_notice_delete_image($image_path)
{
    $file = basename((string)$image_path);
    if ($file !== '' && is_file(system_notice_upload_dir() . '/' . $file)) @unlink(system_notice_upload_dir() . '/' . $file);
}

/*
 * The YouTube video id (11 letters) of a link: youtube.com/watch?v=…, youtu.be/…, /shorts/…,
 * /embed/… or /live/…; '' when it is not a YouTube video link.
 */
function system_notice_youtube_id($url)
{
    $url = trim((string)$url);
    if ($url === '') return '';
    if (preg_match('~^(?:https?://)?(?:www\.|m\.|music\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/)|youtu\.be/|youtube-nocookie\.com/embed/)([A-Za-z0-9_-]{11})~i', $url, $match)) {
        return $match[1];
    }
    return '';
}

// The notice body for display: its photo (if any), its video (if any) and then its text.
function system_notice_body_html($notice)
{
    $html = '';
    $url = system_notice_image_url($notice['image_path'] ?? '');
    if ($url !== '') {
        $html .= '<img src="' . htmlspecialchars($url) . '" alt="' . htmlspecialchars((string)($notice['title'] ?? 'Notice')) . '" class="img-fluid rounded d-block mx-auto mb-2 system-notice-photo" style="max-height:420px">';
    }
    // YouTube video: played in the notice (16:9, the width of the notice).
    $video_id = system_notice_youtube_id($notice['video_url'] ?? '');
    if ($video_id !== '') {
        $html .= '<div class="system-notice-video mb-2" style="position:relative;width:100%;padding-top:56.25%;border-radius:6px;overflow:hidden;background:#000">'
            . '<iframe src="https://www.youtube-nocookie.com/embed/' . $video_id . '?rel=0" title="' . htmlspecialchars((string)($notice['title'] ?? 'Video')) . '" style="position:absolute;inset:0;width:100%;height:100%;border:0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen loading="lazy"></iframe></div>';
    }
    $text = trim((string)($notice['message'] ?? ''));
    if ($text !== '') $html .= '<div>' . nl2br(htmlspecialchars($text)) . '</div>';
    return $html;
}

// Where a notice stands today: visible, scheduled (starts later), expired or hidden.
function system_notice_state($notice, $today = null)
{
    $today = $today ?? date('Y-m-d');
    if (($notice['status'] ?? '') !== 'active') return 'hidden';
    if (!empty($notice['show_from']) && $notice['show_from'] > $today) return 'scheduled';
    if (!empty($notice['show_to']) && $notice['show_to'] < $today) return 'expired';
    return 'visible';
}

// The notice of one kind that shows today, or null.
function system_notice_active($conn, $audience)
{
    if (!($conn instanceof mysqli) || !isset(system_notice_audiences()[$audience]) || !ensure_system_notice_table($conn)) return null;
    $stmt = mysqli_prepare($conn, "SELECT id, title, message, image_path, video_url, published_at FROM system_notices
        WHERE audience=? AND status='active'
        AND (show_from IS NULL OR show_from <= ?)
        AND (show_to IS NULL OR show_to >= ?)
        ORDER BY published_at DESC, id DESC LIMIT 1");
    if (!$stmt) return null;
    // Today in the app's time zone (MySQL's CURDATE() may run on another zone).
    $today = date('Y-m-d');
    mysqli_stmt_bind_param($stmt, 'sss', $audience, $today, $today);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

// Records that a company has seen a notice. True only the first time, so the
// notice pops up once per company and is not shown again on later logins.
function system_notice_mark_seen($conn, $notice_id, $company_id)
{
    if ($notice_id <= 0 || $company_id <= 0) return false;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS system_notice_views (
        notice_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (notice_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $stmt = mysqli_prepare($conn, 'INSERT IGNORE INTO system_notice_views (notice_id, user_id) VALUES (?, ?)');
    if (!$stmt) return false;
    mysqli_stmt_bind_param($stmt, 'ii', $notice_id, $company_id);
    mysqli_stmt_execute($stmt);
    $first = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    return $first;
}
