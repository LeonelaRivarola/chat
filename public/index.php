<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Auth;
use Chat\Core\Http;

Http::securityHeaders();
$user = Auth::user();
if (!$user) {
    header('Location: login.php');
    exit;
}
header('Cache-Control: no-store');
$cfg = json_encode(['user' => $user, 'csrf' => Auth::csrf()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="chat-config" content="<?= htmlspecialchars($cfg, ENT_QUOTES, 'UTF-8') ?>">
<title>Chat de atencion</title>
<link rel="stylesheet" href="assets/app.css?v=<?= filemtime(__DIR__ . '/assets/app.css') ?>">
</head>
<body>
<div id="app" class="app"></div>
<script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>"></script>
</body>
</html>
