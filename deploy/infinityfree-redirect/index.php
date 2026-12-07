<?php
// Cadangan bila mod_rewrite tidak aktif: alihkan ke alamat baru dengan path & query yang sama.
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
if ($uri === '' || $uri[0] !== '/') $uri = '/' . $uri;
header('Location: https://hrismpp-ieg.dnvi.site' . $uri, true, 301);
exit;
