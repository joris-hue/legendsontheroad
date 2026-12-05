<?php
declare(strict_types=1);

function lotAnalyticsStorageDirectory(): string
{
	$webRoot = realpath(__DIR__);
	if ($webRoot === false) {
		throw new RuntimeException('The website root could not be resolved.');
	}

	$configuredDirectory = getenv('LEGENDS_ANALYTICS_DATA_DIR');
	$directory = is_string($configuredDirectory) && $configuredDirectory !== ''
		? $configuredDirectory
		: dirname($webRoot) . DIRECTORY_SEPARATOR . 'analytics-data';

	if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
		throw new RuntimeException('Private analytics storage could not be created.');
	}

	$resolvedDirectory = realpath($directory);
	if ($resolvedDirectory === false || !is_dir($resolvedDirectory) || !is_writable($resolvedDirectory)) {
		throw new RuntimeException('Private analytics storage is unavailable.');
	}

	$normalizedRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $webRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
	$normalizedData = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolvedDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
	$comparisonRoot = DIRECTORY_SEPARATOR === '\\' ? strtolower($normalizedRoot) : $normalizedRoot;
	$comparisonData = DIRECTORY_SEPARATOR === '\\' ? strtolower($normalizedData) : $normalizedData;
	if (strpos($comparisonData, $comparisonRoot) === 0) {
		throw new RuntimeException('Analytics data must be stored outside the public website root.');
	}
	if (!lotAnalyticsSetPrivatePermissions($resolvedDirectory, 0700)) {
		throw new RuntimeException('Private analytics storage permissions could not be enforced.');
	}
	return $resolvedDirectory;
}

function lotAnalyticsSetPrivatePermissions(string $path, int $mode): bool
{
	if (DIRECTORY_SEPARATOR === '\\') {
		return true;
	}
	if (!@chmod($path, $mode)) {
		return false;
	}
	$permissions = @fileperms($path);
	return $permissions !== false && ($permissions & 0077) === 0;
}

function lotAnalyticsWithLock(callable $callback)
{
	$directory = lotAnalyticsStorageDirectory();
	$lockPath = $directory . DIRECTORY_SEPARATOR . 'analytics.lock';
	$handle = @fopen($lockPath, 'c');
	if ($handle === false) {
		throw new RuntimeException('Analytics storage could not be locked.');
	}
	if (!lotAnalyticsSetPrivatePermissions($lockPath, 0600)) {
		fclose($handle);
		throw new RuntimeException('Analytics lock permissions could not be enforced.');
	}
	if (!flock($handle, LOCK_EX)) {
		fclose($handle);
		throw new RuntimeException('Analytics storage could not be locked.');
	}

	try {
		return $callback($directory);
	} finally {
		flock($handle, LOCK_UN);
		fclose($handle);
	}
}

function lotAnalyticsReadJson(string $file, array $default): array
{
	if (!file_exists($file)) {
		return $default;
	}
	if (!is_file($file) || !is_readable($file) || !lotAnalyticsSetPrivatePermissions($file, 0600)) {
		throw new RuntimeException('A private analytics data file is unavailable.');
	}
	$contents = @file_get_contents($file);
	if ($contents === false) {
		throw new RuntimeException('An analytics data file could not be read.');
	}
	$value = json_decode($contents, true);
	if (!is_array($value)) {
		throw new RuntimeException('An analytics data file is invalid.');
	}
	return $value;
}

function lotAnalyticsWriteJson(string $file, array $value): void
{
	$json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($json === false) {
		throw new RuntimeException('Analytics data could not be encoded.');
	}
	$tempFile = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
	$handle = @fopen($tempFile, 'xb');
	if ($handle === false) {
		throw new RuntimeException('A temporary analytics file could not be created.');
	}
	if (!lotAnalyticsSetPrivatePermissions($tempFile, 0600)) {
		fclose($handle);
		@unlink($tempFile);
		throw new RuntimeException('Private analytics file permissions could not be enforced.');
	}

	$offset = 0;
	$length = strlen($json);
	while ($offset < $length) {
		$written = fwrite($handle, substr($json, $offset));
		if ($written === false || $written === 0) {
			fclose($handle);
			@unlink($tempFile);
			throw new RuntimeException('Analytics data could not be written completely.');
		}
		$offset += $written;
	}
	if (!fflush($handle)) {
		fclose($handle);
		@unlink($tempFile);
		throw new RuntimeException('Analytics data could not be flushed to disk.');
	}
	fclose($handle);
	if (!@rename($tempFile, $file)) {
		@unlink($tempFile);
		throw new RuntimeException('Analytics data could not be saved.');
	}
	if (!lotAnalyticsSetPrivatePermissions($file, 0600)) {
		throw new RuntimeException('Private analytics file permissions could not be enforced.');
	}
}

function lotAnalyticsEmptyDay(string $date): array
{
	return [
		'format' => 'lot-analytics-day',
		'version' => 2,
		'date' => $date,
		'visits' => 0,
		'pageviews' => 0,
		'imported_pageviews' => 0,
		'signup_clicks' => 0,
		'pages' => [],
		'sources' => ['instagram' => 0, 'facebook' => 0, 'google' => 0, 'direct' => 0, 'other' => 0],
		'devices' => ['smartphone' => 0, 'tablet' => 0, 'desktop' => 0],
	];
}

function lotAnalyticsReadDay(string $directory, string $date): array
{
	$file = $directory . DIRECTORY_SEPARATOR . $date . '.json';
	$day = lotAnalyticsReadJson($file, lotAnalyticsEmptyDay($date));
	if (
		($day['format'] ?? '') !== 'lot-analytics-day' ||
		($day['version'] ?? 0) !== 2 ||
		($day['date'] ?? '') !== $date ||
		!is_array($day['pages'] ?? null) ||
		!is_array($day['sources'] ?? null) ||
		!is_array($day['devices'] ?? null)
	) {
		throw new RuntimeException('An analytics day file has an unsupported or invalid format.');
	}
	return array_replace_recursive(lotAnalyticsEmptyDay($date), $day);
}

function lotAnalyticsNormalizePage(string $value): ?string
{
	$path = parse_url($value, PHP_URL_PATH);
	if (!is_string($path) || $path === '') {
		return null;
	}
	if ($path === '/index.html' || $path === '/') {
		return '/';
	}
	$allowed = [
		'/blossom-trail.html',
		'/blossom-trail-video.html',
		'/golden-leaves-tour.html',
		'/vorige-rallys.html',
		'/rally-photos.html',
		'/reviews.php',
		'/contact.php',
		'/privacyverklaring.html',
	];
	return in_array($path, $allowed, true) ? $path : null;
}

function lotAnalyticsIsBot(string $userAgent): bool
{
	return $userAgent === '' || preg_match('/bot|crawl|spider|slurp|preview|headless|monitor|uptime|validator|fetcher/i', $userAgent) === 1;
}

function lotAnalyticsDevice(string $userAgent): string
{
	if (preg_match('/ipad|tablet|kindle|silk|playbook/i', $userAgent) === 1) {
		return 'tablet';
	}
	if (preg_match('/mobi|iphone|ipod|android/i', $userAgent) === 1) {
		return 'smartphone';
	}
	return 'desktop';
}

function lotAnalyticsSource(string $referrer, string $requestHost = ''): string
{
	if ($referrer === '') {
		return 'direct';
	}
	$host = strtolower((string) parse_url($referrer, PHP_URL_HOST));
	$host = preg_replace('/:\d+\z/', '', $host) ?? $host;
	$ownHosts = ['legendsontheroad.be', 'www.legendsontheroad.be'];
	$normalizedRequestHost = strtolower($requestHost);
	$normalizedRequestHost = preg_replace('/:\d+\z/', '', $normalizedRequestHost) ?? $normalizedRequestHost;
	if ($host === '' || in_array($host, $ownHosts, true) || ($normalizedRequestHost !== '' && $host === $normalizedRequestHost)) {
		return 'internal';
	}
	if (strpos($host, 'instagram.com') !== false) {
		return 'instagram';
	}
	if (strpos($host, 'facebook.com') !== false || strpos($host, 'fb.com') !== false) {
		return 'facebook';
	}
	if (strpos($host, 'google.') !== false || $host === 'google.com') {
		return 'google';
	}
	return 'other';
}

function lotAnalyticsValidDate(string $value): bool
{
	if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
		return false;
	}
	$date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
	$errors = DateTimeImmutable::getLastErrors();
	return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $date->format('Y-m-d') === $value;
}

function lotAnalyticsRecord(array $payload, string $userAgent, string $requestHost = ''): bool
{
	if (lotAnalyticsIsBot($userAgent)) {
		return false;
	}
	$page = lotAnalyticsNormalizePage(is_string($payload['page'] ?? null) ? $payload['page'] : '');
	$type = $payload['type'] ?? '';
	$event = $payload['event'] ?? '';
	if ($page === null || !in_array($type, ['pageview', 'event'], true)) {
		return false;
	}
	if (($type === 'pageview' && $event !== '') || ($type === 'event' && $event !== 'signup_click')) {
		return false;
	}

	$timestamp = new DateTimeImmutable('now', new DateTimeZone('Europe/Brussels'));
	$date = $timestamp->format('Y-m-d');
	$source = lotAnalyticsSource(is_string($payload['referrer'] ?? null) ? $payload['referrer'] : '', $requestHost);
	$device = lotAnalyticsDevice($userAgent);
	return lotAnalyticsWithLock(static function (string $directory) use ($date, $page, $type, $event, $source, $device): bool {
		$day = lotAnalyticsReadDay($directory, $date);
		if ($type === 'pageview') {
			$day['pageviews']++;
			$day['pages'][$page] = (int) ($day['pages'][$page] ?? 0) + 1;
			if ($source !== 'internal') {
				$day['visits']++;
				$day['sources'][$source] = (int) ($day['sources'][$source] ?? 0) + 1;
				$day['devices'][$device] = (int) ($day['devices'][$device] ?? 0) + 1;
			}
		} else {
			$day['signup_clicks']++;
		}
		lotAnalyticsWriteJson($directory . DIRECTORY_SEPARATOR . $date . '.json', $day);
		lotAnalyticsPrune($directory, $date);
		return true;
	});
}

function lotAnalyticsPrune(string $directory, string $today): void
{
	$markerFile = $directory . DIRECTORY_SEPARATOR . 'retention.json';
	$marker = lotAnalyticsReadJson($markerFile, ['format' => 'lot-analytics-retention', 'version' => 1, 'last_run' => '']);
	if (($marker['format'] ?? '') !== 'lot-analytics-retention' || ($marker['version'] ?? 0) !== 1) {
		throw new RuntimeException('The analytics retention marker is invalid.');
	}
	if (($marker['last_run'] ?? '') === $today) {
		return;
	}
	$cutoff = (new DateTimeImmutable($today, new DateTimeZone('Europe/Brussels')))->modify('-14 months')->format('Y-m-d');
	$files = @scandir($directory);
	if (!is_array($files)) {
		throw new RuntimeException('Analytics retention cleanup could not inspect storage.');
	}
	foreach ($files as $file) {
		if (preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})\.json\z/', $file, $match) === 1 && $match[1] < $cutoff) {
			if (!@unlink($directory . DIRECTORY_SEPARATOR . $file)) {
				throw new RuntimeException('Expired analytics data could not be removed.');
			}
		}
	}
	lotAnalyticsWriteJson($markerFile, ['format' => 'lot-analytics-retention', 'version' => 1, 'last_run' => $today]);
}

function lotAnalyticsBucket(string $date, string $granularity): string
{
	$dateObject = new DateTimeImmutable($date, new DateTimeZone('Europe/Brussels'));
	if ($granularity === 'week') {
		return $dateObject->format('o-\WW');
	}
	if ($granularity === 'month') {
		return $dateObject->format('Y-m');
	}
	if ($granularity === 'year') {
		return $dateObject->format('Y');
	}
	return $date;
}

function lotAnalyticsReadRange(string $from, string $to, string $granularity): array
{
	if (!lotAnalyticsValidDate($from) || !lotAnalyticsValidDate($to) || $from > $to || !in_array($granularity, ['day', 'week', 'month', 'year'], true)) {
		throw new RuntimeException('The selected analytics period is invalid.');
	}
	$start = new DateTimeImmutable($from, new DateTimeZone('Europe/Brussels'));
	$end = new DateTimeImmutable($to, new DateTimeZone('Europe/Brussels'));
	if ((int) $start->diff($end)->format('%a') > 730) {
		throw new RuntimeException('Analytics periods may not exceed two years.');
	}

	return lotAnalyticsWithLock(static function (string $directory) use ($from, $to, $granularity, $start, $end): array {
		$result = [
			'visits' => 0,
			'pageviews' => 0,
			'imported_pageviews' => 0,
			'signup_clicks' => 0,
			'pages' => [],
			'sources' => ['instagram' => 0, 'facebook' => 0, 'google' => 0, 'direct' => 0, 'other' => 0],
			'devices' => ['smartphone' => 0, 'tablet' => 0, 'desktop' => 0],
			'series' => [],
		];
		$period = new DatePeriod($start, new DateInterval('P1D'), $end->modify('+1 day'));
		foreach ($period as $dateObject) {
			$date = $dateObject->format('Y-m-d');
			$day = lotAnalyticsReadDay($directory, $date);
			$bucket = lotAnalyticsBucket($date, $granularity);
			if (!isset($result['series'][$bucket])) {
				$result['series'][$bucket] = ['label' => $bucket, 'visits' => 0, 'pageviews' => 0, 'signup_clicks' => 0];
			}
			$result['visits'] += (int) $day['visits'];
			$result['pageviews'] += (int) $day['pageviews'];
			$result['imported_pageviews'] += (int) $day['imported_pageviews'];
			$result['signup_clicks'] += (int) $day['signup_clicks'];
			$result['series'][$bucket]['visits'] += (int) $day['visits'];
			$result['series'][$bucket]['pageviews'] += (int) $day['pageviews'];
			$result['series'][$bucket]['signup_clicks'] += (int) $day['signup_clicks'];
			foreach ($day['pages'] as $page => $views) {
				$result['pages'][$page] = (int) ($result['pages'][$page] ?? 0) + (int) $views;
			}
			foreach ($result['sources'] as $source => $count) {
				$result['sources'][$source] += (int) ($day['sources'][$source] ?? 0);
			}
			foreach ($result['devices'] as $device => $count) {
				$result['devices'][$device] += (int) ($day['devices'][$device] ?? 0);
			}
		}
		ksort($result['series']);
		arsort($result['pages']);
		return $result;
	});
}

function lotAnalyticsImportAccessLog(string $filePath, string $from, string $to): array
{
	$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Brussels')))->format('Y-m-d');
	if (!lotAnalyticsValidDate($from) || !lotAnalyticsValidDate($to) || $from < '2026-11-11' || $from > $to || $to > $today) {
		throw new RuntimeException('Choose a valid import period from 11 November 2026 up to today.');
	}
	$size = @filesize($filePath);
	if (!is_file($filePath) || !is_readable($filePath) || $size === false || $size > 20 * 1024 * 1024) {
		throw new RuntimeException('The access-log file is unavailable or exceeds the 20 MB limit.');
	}
	$checksum = hash_file('sha256', $filePath);
	if (!is_string($checksum)) {
		throw new RuntimeException('The access-log file could not be checked.');
	}

	return lotAnalyticsWithLock(static function (string $directory) use ($filePath, $from, $to, $checksum): array {
		$manifestFile = $directory . DIRECTORY_SEPARATOR . 'imports.json';
		$manifest = lotAnalyticsReadJson($manifestFile, ['format' => 'lot-analytics-imports', 'version' => 1, 'files' => []]);
		if (($manifest['format'] ?? '') !== 'lot-analytics-imports' || ($manifest['version'] ?? 0) !== 1 || !is_array($manifest['files'] ?? null)) {
			throw new RuntimeException('The analytics import record has an unsupported or invalid format.');
		}
		if (isset($manifest['files'][$checksum])) {
			throw new RuntimeException('This exact access-log file has already been imported.');
		}
		foreach ($manifest['files'] as $previous) {
			if (
				is_array($previous) &&
				is_string($previous['from'] ?? null) &&
				is_string($previous['to'] ?? null) &&
				$from <= $previous['to'] &&
				$to >= $previous['from']
			) {
				throw new RuntimeException('This date range overlaps an earlier import; import only non-overlapping log periods.');
			}
		}

		$daily = [];
		$processed = 0;
		$skipped = 0;
		$lines = 0;
		$handle = @fopen($filePath, 'rb');
		if ($handle === false) {
			throw new RuntimeException('The access-log file could not be opened.');
		}
		$pattern = '/^\S+ \S+ \S+ \[([^\]]+)\] "([A-Z]+) ([^ "]+) HTTP\/[0-9.]+" ([0-9]{3}) \S+ "([^"]*)" "([^"]*)"/';
		try {
			while (($line = fgets($handle, 8192)) !== false) {
				$lines++;
				if ($lines > 200000) {
					throw new RuntimeException('This log file exceeds the 200,000-line import limit; split it into smaller files.');
				}
				if (strlen($line) >= 8191 && substr($line, -1) !== "\n") {
					while (($tail = fgets($handle, 8192)) !== false && substr($tail, -1) !== "\n") {
					}
					$skipped++;
					continue;
				}
				if (preg_match($pattern, trim($line), $match) !== 1) {
					$skipped++;
					continue;
				}
				$method = $match[2];
				$request = $match[3];
				$status = (int) $match[4];
				$referrer = $match[5] === '-' ? '' : $match[5];
				$userAgent = $match[6];
				if ($method !== 'GET' || $status < 200 || $status >= 400 || lotAnalyticsIsBot($userAgent)) {
					$skipped++;
					continue;
				}
				$dateTime = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $match[1]);
				if ($dateTime === false) {
					$skipped++;
					continue;
				}
				$dateTime = $dateTime->setTimezone(new DateTimeZone('Europe/Brussels'));
				$date = $dateTime->format('Y-m-d');
				if ($date < $from || $date > $to) {
					$skipped++;
					continue;
				}
				$page = lotAnalyticsNormalizePage($request);
				if ($page === null) {
					$skipped++;
					continue;
				}
				$source = lotAnalyticsSource($referrer);
				if (!isset($daily[$date])) {
					$daily[$date] = lotAnalyticsReadDay($directory, $date);
				}
				$daily[$date]['pageviews']++;
				$daily[$date]['imported_pageviews']++;
				$daily[$date]['pages'][$page] = (int) ($daily[$date]['pages'][$page] ?? 0) + 1;
				if ($source !== 'internal') {
					$daily[$date]['visits']++;
					$daily[$date]['sources'][$source] = (int) ($daily[$date]['sources'][$source] ?? 0) + 1;
					$device = lotAnalyticsDevice($userAgent);
					$daily[$date]['devices'][$device] = (int) ($daily[$date]['devices'][$device] ?? 0) + 1;
				}
				$processed++;
			}
		} finally {
			fclose($handle);
		}
		if ($processed === 0) {
			throw new RuntimeException('No supported page requests were found. The importer expects Nginx/Apache combined access-log lines.');
		}
		foreach ($daily as $day) {
			lotAnalyticsWriteJson($directory . DIRECTORY_SEPARATOR . $day['date'] . '.json', $day);
		}
		$manifest['files'][$checksum] = [
			'from' => $from,
			'to' => $to,
			'processed' => $processed,
			'imported_at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Brussels')))->format(DateTimeInterface::ATOM),
		];
		lotAnalyticsWriteJson($manifestFile, $manifest);
		lotAnalyticsPrune($directory, (new DateTimeImmutable('today', new DateTimeZone('Europe/Brussels')))->format('Y-m-d'));
		return ['processed' => $processed, 'skipped' => $skipped, 'lines' => $lines];
	});
}
