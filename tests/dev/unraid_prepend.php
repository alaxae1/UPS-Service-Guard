<?php

/**
 * Emulation of Unraid's /usr/local/emhttp/webGui/include/local_prepend.php CSRF handling
 * (unraid/webgui, emhttp/plugins/dynamix/include/local_prepend.php): every POST must carry
 * csrf_token (field or X-CSRF-Token header); after the check the token is REMOVED from $_POST
 * and $_SERVER. Plugin endpoints never see it - the cause of the 0.1.0 "invalid CSRF token" bug.
 */

declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $ugVar = parse_ini_file((string)getenv('UPSGUARD_VAR_INI'));
    $ugToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if (!is_array($ugVar) || !isset($ugVar['csrf_token']) || $ugToken === null || !hash_equals($ugVar['csrf_token'], (string)$ugToken)) {
        http_response_code(403);
        exit(json_encode(['error' => 'csrf_token rejected by Unraid']));
    }
    unset($_POST['csrf_token'], $_SERVER['HTTP_X_CSRF_TOKEN'], $ugVar, $ugToken);
}
