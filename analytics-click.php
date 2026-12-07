<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	header('Allow: POST');
	http_response_code(405);
	exit;
}

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

require_once __DIR__ . '/analytics_store.php';

try {
	lotAnalyticsRecordSignupClick();
} catch (RuntimeException $exception) {
	error_log('Anonymous signup click aggregation failed: ' . $exception->getMessage());
	http_response_code(503);
	exit;
}

http_response_code(204);
