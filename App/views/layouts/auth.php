<?php
$pageStyles = is_array($pageStyles ?? null) ? $pageStyles : [];
$pageStyles[] = '/assets/css/auth.css';
$pageStyles = array_values(array_unique($pageStyles));
$content = '<div class="auth-page">' . ($content ?? '') . '</div>';

require __DIR__ . '/main.php';
