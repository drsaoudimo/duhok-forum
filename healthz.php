<?php
/**
 * Duhok Forum - lightweight container liveness check for Render healthCheckPath.
 * Does not touch the database or sessions so idle cloud DBs can sleep cleanly.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo '{"status":"ok"}';
