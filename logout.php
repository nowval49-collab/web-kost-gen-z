<?php

require_once 'config/functions.php';

$_SESSION = [];

session_destroy();

header("Location: index.php");
exit;