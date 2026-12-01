<?php
require_once __DIR__ . '/config/db.php';

limpiarSesionLocal();

header('Location: index.php');
exit;
