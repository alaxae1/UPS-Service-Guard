<?php
/**
 * Development preview of the WebGUI page with mocked Unraid + mocked upsc/docker/virsh.
 * Start with tests/dev/serve.sh, never on a real server.
 */
$plugin = realpath(__DIR__ . '/../../source/upsguard/usr/local/emhttp/plugins/upsguard');
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($uri, '/plugins/upsguard/')) {
    $rel = substr($uri, strlen('/plugins/upsguard/'));
    $file = realpath($plugin . '/' . $rel);
    if ($file === false || !str_starts_with($file, $plugin)) {
        http_response_code(404);
        return true;
    }
    if (str_ends_with($file, '.php')) {
        require __DIR__ . '/unraid_prepend.php'; // same CSRF handling as a real Unraid server
        require $file;
        return true;
    }
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png'];
    header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile($file);
    return true;
}
$page = file_get_contents($plugin . '/UPSGuard.page');
$body = substr($page, strpos($page, "\n---\n") + 5);
$ini = parse_ini_file(getenv('UPSGUARD_VAR_INI'));
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>UPS Service Guard – podgląd</title>
<style>body{margin:0;background:#f2f2f2;font-family:Arial,sans-serif;color:#333}#hdr{height:56px;background:#1c1c1c;color:#ff8c2f;display:flex;align-items:center;padding:0 20px;font-weight:bold}
#menu{background:#2b2b2b;color:#ddd;padding:8px 20px;font-size:13px}.content{max-width:1300px;margin:0 auto;padding:12px}
/* simulate Unraid global form styles that must not leak into the plugin */
input,select{border:0;border-bottom:1px solid #999;background:transparent;font-size:15px}button{background:#ff8c2f;color:#fff;border:0;padding:8px 14px}</style>
<script>var csrf_token = <?=json_encode($ini['csrf_token'])?>;</script></head>
<body><div id="hdr">UNRAID (mock)</div><div id="menu">Main · Shares · Users · Settings · Plugins · Docker · VMs · Tools</div>
<div class="content"><?php eval('?>' . $body); ?></div></body></html>
