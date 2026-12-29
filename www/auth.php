<?php
require_once 'config.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$username = $_POST['username'] ?? '';
	$password = $_POST['password'] ?? '';
	
	$db = initDatabase();
	$stmt = $db->prepare('SELECT password FROM users WHERE username = ?');
	$stmt->bindValue(1, $username, SQLITE3_TEXT);
	$result = $stmt->execute();
	$user = $result->fetchArray(SQLITE3_ASSOC);
	
	if ($user && password_verify($password, $user['password'])) {
		session_regenerate_id(true);
		$_SESSION['authenticated'] = true;
		$_SESSION['must_change_password'] = ($password === 'admin');
		$_SESSION['username'] = $username;
		header('Location: index.php');
		exit;
	} else {
		$error = 'Неверные учетные данные';
	}
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>MikroTik Backup System</title>
	<link rel="stylesheet" href="app.css?v=<?= @filemtime(__DIR__ . '/app.css') ?>">
</head>
<body class="app" data-theme="<?= ($_COOKIE['theme'] ?? '') === 'light' ? 'light' : 'dark' ?>">
	<main class="mk-login">
		<form method="POST" class="panel-card">
			<h1>MikroTik Backup System</h1>
			<?php if ($error): ?>
				<div class="mk-notice bad" role="alert"><?= htmlspecialchars($error) ?></div>
			<?php endif; ?>
			<label class="fl"><span>Логин</span><span class="field"><input type="text" name="username" placeholder="Введите логин" autocomplete="username" required autofocus></span></label>
			<label class="fl"><span>Пароль</span><span class="field"><input type="password" name="password" placeholder="Введите пароль" autocomplete="current-password" required></span></label>
			<button type="submit" class="btn primary" style="justify-content:center;height:34px">Войти в систему</button>
		</form>
	</main>
</body>
</html>
