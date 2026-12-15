<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Auth;
use Chat\Core\Http;

Http::securityHeaders();
Auth::start();

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = (string) ($_POST['csrf'] ?? '');
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        $error = 'La sesion expiro. Intenta de nuevo.';
    } else {
        $r = Auth::login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
        if (is_array($r)) {
            header('Location: ./');
            exit;
        }
        $error = $r;
    }
}
if (Auth::user()) {
    header('Location: ./');
    exit;
}
$csrf = Auth::csrf();
header('Cache-Control: no-store');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ingresar | Chat de atencion</title>
<link rel="stylesheet" href="assets/app.css">
</head>
<body class="login-page">
<form class="login-card" method="post" action="login.php" autocomplete="on">
  <div class="login-logo" aria-hidden="true">
    <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.4 8.4 0 0 1-12.3 7.4L3 20.5l1.7-5.4A8.4 8.4 0 1 1 21 11.5z"/></svg>
  </div>
  <h1>Chat de atencion</h1>
  <p class="muted">Ingresa con tu usuario de operador</p>
  <?php if ($error !== ''): ?><div class="alert" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
  <label>Email<input type="email" name="email" required autofocus autocomplete="username"></label>
  <label>Contrasena<input type="password" name="password" required autocomplete="current-password"></label>
  <button class="btn primary" type="submit">Ingresar</button>
</form>
</body>
</html>
