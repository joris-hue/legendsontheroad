<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	http_response_code(405);
	header('Allow: POST');
	exit;
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 4096) {
	http_response_code(413);
	exit;
}
$contentType = strtolower(trim(explode(';', is_string($_SERVER['CONTENT_TYPE'] ?? null) ? $_SERVER['CONTENT_TYPE'] : '')[0]));
if ($contentType !== 'application/json') {
	http_response_code(415);
	exit;
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (is_string($origin) && $origin !== '') {
	$originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
	$requestHost = strtolower((string) parse_url('//' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
	if ($originHost === '' || $requestHost === '' || !hash_equals($requestHost, $originHost)) {
		http_response_code(403);
		exit;
	}
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 4096) {
	http_response_code(400);
	exit;
}
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
	http_response_code(400);
	exit;
}

require_once __DIR__ . '/analytics_store.php';
try {
	if (!lotAnalyticsRecord(
		$payload,
		is_string($_SERVER['HTTP_USER_AGENT'] ?? null) ? $_SERVER['HTTP_USER_AGENT'] : '',
		is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : ''
	)) {
		http_response_code(204);
		exit;
	}
	http_response_code(204);
} catch (RuntimeException $exception) {
	error_log('Website analytics collection failed: ' . $exception->getMessage());
	http_response_code(503);
}
