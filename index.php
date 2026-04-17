<?php
// 1. --- SYSTEM OVERRIDES ---
ini_set('max_execution_time', '0');
ini_set('max_input_time', '0');
ini_set('default_socket_timeout', '-1');
set_time_limit(0);
ignore_user_abort(false);

/**
 * PATH FINDER HELPER
 * Dynamically finds the absolute path of an executable
 */
function find_binary($name) {
    // 1. Check common Termux paths first (since it's a unique environment)
    $termux_bin = "/data/data/com.termux/files/usr/bin/" . $name;
    $termux_pipx = "/data/data/com.termux/files/home/.local/bin/" . $name;

    if (is_executable($termux_bin)) return $termux_bin;
    if (is_executable($termux_pipx)) return $termux_pipx;

    // 2. Use system 'which' command for standard Linux/macOS environments
    $path = shell_exec("which " . escapeshellarg($name));
    $path = trim($path);

    if (!empty($path) && is_executable($path)) {
        return $path;
    }

    return null; // Not found
}

// Locate our tools
$ffmpeg_path = find_binary('ffmpeg');
$ytdlp_path = find_binary('yt-dlp');

// Setup Cache Directory for Replayability
$cache_dir = __DIR__ . '/cache';
if (!is_dir($cache_dir)) {
    @mkdir($cache_dir, 0755, true);
}

// 2. --- TELEMETRY ENDPOINT ---
if (isset($_GET['ajax_status'])) {
    header('Content-Type: application/json');
    
    // Check if the file is already fully cached
    if (!empty($_GET['check_cache']) && !empty($_GET['res'])) {
        $hash = md5($_GET['check_cache'] . $_GET['res']);
        if (file_exists("$cache_dir/$hash.done")) {
            echo json_encode(['state' => 'cached', 'speed' => 'MAX', 'fps' => '--', 'bitrate' => '--', 'time' => 'Cached']);
            exit;
        }
    }
    
    $log_file = 'ffmpeg_error.log';
    if (!file_exists($log_file)) { echo json_encode(['status' => 'Waiting...']); exit; }

    $last_modified = filemtime($log_file);
    $idle_time = time() - $last_modified;
    $log_tail = shell_exec("tail -n 5 " . escapeshellarg($log_file));
    $is_completed = (strpos($log_tail, 'muxing overhead') !== false);

    $pattern = '/frame=\s*(\d+).*fps=\s*([\d\.]+).*time=([\d:\.]+).*bitrate=\s*([\d\.\w\/]+).*speed=\s*([\d\.x]+)/i';

    if (preg_match($pattern, $log_tail, $matches)) {
        $response = ['frame' => $matches[1], 'fps' => $matches[2], 'time' => $matches[3], 'bitrate' => $matches[4], 'speed' => $matches[5], 'state' => 'running'];
        if ($is_completed) { $response['state'] = 'completed'; $response['speed'] = '0.0x'; }
        elseif ($idle_time > 3) { $response['state'] = 'underload'; $response['speed'] = '0.0x'; }
        echo json_encode($response);
    } else {
        echo json_encode(['status' => 'Syncing...']);
    }
    exit;
}

// 3. --- STREAMING ENGINE ---
if (isset($_GET['stream']) && !empty($_GET['stream'])) {
    if (!$ffmpeg_path || !$ytdlp_path) {
        die("Critical Error: ffmpeg or yt-dlp not found in system PATH.");
    }

    $input_url = filter_var($_GET['stream'], FILTER_SANITIZE_URL);
    $res = $_GET['res'] ?? '1080';
    
    // Cache Identification
    $hash = md5($input_url . $res);
    $cache_file = "$cache_dir/$hash.mp4";
    $done_file = "$cache_dir/$hash.done";
    $lock_file = "$cache_dir/$hash.lock";

    // If fully cached, redirect to static file to allow perfect native Replaying & Seeking
    if (file_exists($done_file) && file_exists($cache_file)) {
        header("Location: cache/$hash.mp4");
        exit;
    }

    if (file_exists('ffmpeg_error.log')) @unlink('ffmpeg_error.log');

    $safe_url = escapeshellarg($input_url);

    // Resolution & High-Bitrate Logic
    switch ($res) {
        case '360': $fmt = "bestvideo[height<=360]+bestaudio/best[height<=360]/best"; $bit = "-b:v 1500k -maxrate 1500k -bufsize 3000k"; break;
        case '720': $fmt = "bestvideo[height<=720]+bestaudio/best[height<=720]/best"; $bit = "-b:v 3500k -maxrate 3500k -bufsize 7000k"; break;
        case 'best': $fmt = "bestvideo+bestaudio/best"; $bit = "-b:v 8000k -maxrate 8000k -bufsize 16000k"; break;
        case '1080': default: $fmt = "bestvideo[height<=1080]+bestaudio/best[height<=1080]/best"; $bit = "-b:v 5000k -maxrate 5000k -bufsize 10000k"; break;
    }

    $ytdlp_cmd = "{$ytdlp_path} -f \"{$fmt}\" --get-url {$safe_url} 2>/dev/null";
    $urls = array_values(array_filter(explode("\n", trim(shell_exec($ytdlp_cmd)))));
    if (empty($urls)) die("Extraction failed.");

    $ua = escapeshellarg("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36");
    if (count($urls) >= 2) {
        $v = escapeshellarg($urls[0]); $a = escapeshellarg($urls[1]);
        $inputs = "-reconnect 1 -reconnect_streamed 1 -reconnect_delay_max 5 -user_agent {$ua} -i {$v} -reconnect 1 -reconnect_streamed 1 -reconnect_delay_max 5 -user_agent {$ua} -i {$a} -map 0:v:0 -map 1:a:0";
    } else {
        $v = escapeshellarg($urls[0]);
        $inputs = "-reconnect 1 -reconnect_streamed 1 -reconnect_delay_max 5 -user_agent {$ua} -i {$v}";
    }

    $ffmpeg_cmd = "{$ffmpeg_path} {$inputs} -c:v libx264 -preset ultrafast {$bit} -c:a aac -f mp4 -movflags frag_keyframe+empty_moov+default_base_moof pipe:1 2>ffmpeg_error.log";

    // Setup caching stream output
    $is_caching = false;
    $out_file = null;
    
    if (is_dir($cache_dir) && is_writable($cache_dir) && !file_exists($lock_file)) {
        @file_put_contents($lock_file, time());
        $is_caching = true;
        $out_file = @fopen($cache_file, 'w');
    }

    while (ob_get_level()) ob_end_clean();
    header("Content-Type: video/mp4");
    header("X-Accel-Buffering: no"); 
    header("Connection: keep-alive");

    $fp = popen($ffmpeg_cmd, "r");
    $aborted = false;
    
    while (!feof($fp)) { 
        $chunk = fread($fp, 8192); 
        echo $chunk; 
        
        if ($is_caching && $out_file) {
            @fwrite($out_file, $chunk);
        }
        
        flush(); 
        
        if (connection_aborted()) { 
            $aborted = true;
            break; 
        } 
    }
    
    if ($is_caching) {
        if ($out_file) fclose($out_file);
        if (!$aborted) {
            @file_put_contents($done_file, "1"); // Mark complete
        } else {
            @unlink($cache_file); // Remove broken partial file if disconnected early
        }
        @unlink($lock_file);
    }
    
    pclose($fp);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Universal Transcoder Gateway</title>
    <style>
        :root { --bg: #0f172a; --panel: #1e293b; --accent: #38bdf8; --text: #f8fafc; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg); color: var(--text); max-width: 1000px; margin: 2rem auto; padding: 0 1rem; }
        .controls { background: var(--panel); padding: 1.5rem; border-radius: 12px; margin-bottom: 2rem; border: 1px solid #334155; }
        .flex { display: flex; gap: 10px; flex-wrap: wrap; }
        input { flex: 1; min-width: 250px; padding: 12px; border-radius: 6px; border: 1px solid #334155; background: #0f172a; color: white; }
        select, button { padding: 12px; border-radius: 6px; border: none; cursor: pointer; font-weight: bold; }
        button { background: var(--accent); color: #0f172a; }
        .grid { display: grid; grid-template-columns: 2fr 1fr; gap: 20px; }
        @media (max-width: 768px) { .grid { grid-template-columns: 1fr; } }
        video { width: 100%; border-radius: 12px; background: #000; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.5); }
        .stats { background: var(--panel); padding: 1.5rem; border-radius: 12px; font-family: 'Courier New', Courier, monospace; border: 1px solid #334155; }
        .row { display: flex; justify-content: space-between; margin-bottom: 10px; border-bottom: 1px solid #334155; padding-bottom: 5px; }
        .val { color: #22c55e; font-weight: bold; }
        .speed-fast { color: #38bdf8; } .speed-slow { color: #ef4444; }
        .error-banner { background: #7f1d1d; color: #fecaca; padding: 10px; border-radius: 6px; margin-bottom: 1rem; display: <?=(!$ffmpeg_path || !$ytdlp_path) ? 'block' : 'none'?>; }
    </style>
</head>
<body>
    <h2>Transcoder Gateway</h2>

    <div class="error-banner">
        ⚠️ <strong>System Error:</strong> Binary tools not found. Ensure FFmpeg and yt-dlp are installed.
    </div>

    <div class="controls">
        <form method="GET" action="index.php">
            <div class="flex">
                <input type="url" name="url" placeholder="Paste video link here..." required value="<?=htmlspecialchars($_GET['url'] ?? '')?>">
                <select name="res">
                    <option value="360" <?=($_GET['res']??'')=='360'?'selected':''?>>360p</option>
                    <option value="720" <?=($_GET['res']??'')=='720'?'selected':''?>>720p</option>
                    <option value="1080" <?=($_GET['res']??'1080')=='1080'?'selected':''?>>1080p</option>
                    <option value="best" <?=($_GET['res']??'')=='best'?'selected':''?>>Max Quality</option>
                </select>
                <button type="submit">STREAM</button>
            </div>
        </form>
    </div>

    <?php if (isset($_GET['url']) && $ffmpeg_path && $ytdlp_path): ?>
    <div class="grid">
        <video controls autoplay><source src="index.php?stream=<?=urlencode($_GET['url'])?>&res=<?=($_GET['res']??'1080')?>" type="video/mp4"></video>
        <div class="stats">
            <h4 style="margin:0 0 15px 0; color:var(--accent)">SYSTEM TELEMETRY</h4>
            <div id="msg" style="font-size:0.8rem; margin-bottom:10px; color:#94a3b8">Initializing Pipeline...</div>
            <div class="row"><span>Engine Speed</span><span class="val" id="s">--</span></div>
            <div class="row"><span>Framerate</span><span class="val" id="f">--</span></div>
            <div class="row"><span>Bitrate</span><span class="val" id="b">--</span></div>
            <div class="row"><span>Transcoded</span><span class="val" id="t">--</span></div>
            <div style="font-size: 0.7rem; color: #475569; margin-top: 20px;">
                FFmpeg: <?=basename($ffmpeg_path)?><br>
                yt-dlp: <?=basename($ytdlp_path)?>
            </div>
        </div>
    </div>
    <script>
        const status = document.getElementById('msg');
        const urlParams = new URLSearchParams(window.location.search);
        const videoUrl = urlParams.get('url');
        const videoRes = urlParams.get('res') || '1080';

        if (videoUrl) {
            const poll = setInterval(() => {
                fetch(`index.php?ajax_status=1&check_cache=${encodeURIComponent(videoUrl)}&res=${videoRes}`)
                .then(r => r.json()).then(d => {
                    if (d.state === 'cached') {
                        status.textContent = '📦 Playing from Cache (Replayable)';
                        document.getElementById('s').textContent = d.speed;
                        document.getElementById('f').textContent = d.fps;
                        document.getElementById('b').textContent = d.bitrate;
                        document.getElementById('t').textContent = d.time;
                        document.getElementById('s').className = 'val speed-fast';
                        clearInterval(poll);
                    } else if (d.speed) {
                        document.getElementById('s').textContent = d.speed;
                        document.getElementById('f').textContent = d.fps;
                        document.getElementById('b').textContent = d.bitrate;
                        document.getElementById('t').textContent = d.time;
                        const v = parseFloat(d.speed);
                        document.getElementById('s').className = v >= 1.0 ? 'val speed-fast' : 'val speed-slow';

                        if (d.state === 'completed') {
                            status.textContent = '✅ Transcoding Finished & Cached';
                            clearInterval(poll);
                        } else if (d.state === 'underload') {
                            status.textContent = '⚠️ Network Underload...';
                        } else {
                            status.textContent = '⚡ Active Transcoding';
                        }
                    }
                }).catch(() => {});
            }, 1000);
        }
    </script>
    <?php endif; ?>
</body>
</html>
