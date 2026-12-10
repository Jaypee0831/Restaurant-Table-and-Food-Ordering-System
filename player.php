<?php
require_once __DIR__ . "/includes/functions.php";

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";
$rawBase = "/Restaurant Management & Table Reservation";

$go = trim((string)($_GET["go"] ?? ""));
// Allow only local relative paths within this app to prevent open redirects
$targetPath = $base . "/index.php";
if ($go !== "" && str_starts_with($go, "/") && !str_starts_with($go, "//")) {
    if (str_starts_with($go, $base . "/") || str_starts_with($go, $rawBase . "/") || $go === $base || $go === $rawBase) {
        $targetPath = $go;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bella Vista Dining</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        html, body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            overflow: hidden;
            background: #F9F7F2;
        }
        #bellaStageFrame {
            width: 100%;
            height: 100%;
            border: 0;
            display: block;
        }
        #bgmToggleBtn {
            position: fixed;
            bottom: 24px;
            left: 78px;
            z-index: 10000;
            background: rgba(55, 70, 60, 0.92);
            color: #fff;
            border: 1px solid rgba(255, 255, 255, 0.22);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
        }
    </style>
</head>
<body>
    <iframe id="bellaStageFrame" name="bellaStageFrame" src="<?= e($targetPath) ?>" allow="autoplay"></iframe>

    <audio id="bellaBgm" loop preload="auto">
        <source src="<?= $base ?>/assets/audio/bgm.mp3" type="audio/mpeg">
    </audio>

    <button type="button"
            id="bgmToggleBtn"
            class="btn btn-sm rounded-pill shadow d-inline-flex align-items-center gap-2 px-3 py-2"
            title="Toggle Background Music">
        <i class="bi bi-volume-mute-fill" id="bgmIcon"></i>
        <span class="small fw-semibold d-none d-sm-inline" id="bgmLabel">Music Off</span>
    </button>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const frame = document.getElementById('bellaStageFrame');
        const audio = document.getElementById('bellaBgm');
        const btn = document.getElementById('bgmToggleBtn');
        const icon = document.getElementById('bgmIcon');
        const label = document.getElementById('bgmLabel');
        const playerBase = <?= json_encode($base . "/player.php") ?>;

        audio.volume = 0.25;

        function updateUi(playing) {
            icon.className = playing ? 'bi bi-volume-up-fill text-warning' : 'bi bi-volume-mute-fill';
            if (label) label.textContent = playing ? 'Music On' : 'Music Off';
        }

        function startAudio() {
            return audio.play().then(() => {
                localStorage.setItem('bella_bgm', 'on');
                updateUi(true);
            }).catch(() => {
                updateUi(false);
            });
        }

        if (localStorage.getItem('bella_bgm') === 'on') {
            startAudio();
        } else {
            updateUi(false);
        }

        // Fallback: if browser blocked autoplay on reload, resume on first click anywhere inside iframe or shell
        function unlockOnGesture() {
            if (localStorage.getItem('bella_bgm') === 'on' && audio.paused) {
                startAudio();
            }
        }
        document.addEventListener('pointerdown', unlockOnGesture, { passive: true });

        btn.addEventListener('click', () => {
            if (audio.paused) {
                startAudio();
            } else {
                audio.pause();
                localStorage.setItem('bella_bgm', 'off');
                updateUi(false);
            }
        });

        frame.addEventListener('load', () => {
            try {
                const doc = frame.contentDocument;
                if (doc && doc.title) {
                    document.title = doc.title;
                }
                const loc = frame.contentWindow.location;
                const rel = loc.pathname + loc.search;
                history.replaceState(null, '', playerBase + '?go=' + encodeURIComponent(rel));
                if (doc) {
                    doc.addEventListener('pointerdown', unlockOnGesture, { passive: true });
                }
            } catch (e) {}
        });
    });
    </script>
</body>
</html>
