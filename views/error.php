<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Кабинет покупателя</title>
  <link rel="stylesheet" href="assets/portal.css">
</head>
<body>
  <main class="problem">
    <h1>Кабинет покупателя</h1>
    <p><?= htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    <a class="button" href="./">К заявке</a>
  </main>
</body>
</html>
