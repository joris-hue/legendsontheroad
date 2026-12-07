<?php
declare(strict_types=1);

ini_set('session.cookie_httponly', '1');
ini_set('session.use_strict_mode', '1');
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$isLoopback = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$secureTransport = $isHttps || $isLoopback;
if (!headers_sent()) {
	session_set_cookie_params([
		'lifetime' => 0,
		'path' => '/',
		'domain' => '',
		'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
		'httponly' => true,
		'samesite' => 'Strict',
	]);
	header('Cache-Control: no-store, private');
	header('X-Content-Type-Options: nosniff');
	header('Referrer-Policy: no-referrer');
}
session_start();

require_once __DIR__ . '/review_store.php';
require_once __DIR__ . '/analytics_store.php';

function escapeAdmin(string $value): string
{
	return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function postedAdminString(string $key): string
{
	$value = $_POST[$key] ?? '';
	return is_string($value) ? $value : '';
}

function ensureAdminCsrf(): string
{
	if (!isset($_SESSION['review_admin_csrf'])) {
		$_SESSION['review_admin_csrf'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['review_admin_csrf'];
}

function adminConfigured(array $admin): bool
{
	$hash = $admin['password_hash'] ?? null;
	return is_string($hash) && password_get_info($hash)['algo'] !== null;
}

function adminChallengeForSession(array $admin): ?array
{
	$challenge = $admin['challenge'] ?? null;
	if (
		!is_array($challenge) ||
		(int) ($challenge['expires_at'] ?? 0) <= time() ||
		!hash_equals((string) ($challenge['session_hash'] ?? ''), hash('sha256', session_id()))
	) {
		return null;
	}
	return $challenge;
}

function analyticsAdminSummary(array $data): array
{
	$pages = is_array($data['pages'] ?? null) ? $data['pages'] : [];
	return [
		'visits' => (int) ($data['visits'] ?? 0),
		'pageviews' => (int) ($data['pageviews'] ?? 0),
		'imported_pageviews' => (int) ($data['imported_pageviews'] ?? 0),
		'signup_clicks' => (int) ($data['signup_clicks'] ?? 0),
		'sources' => is_array($data['sources'] ?? null) ? $data['sources'] : [],
		'devices' => is_array($data['devices'] ?? null) ? $data['devices'] : [],
		'pages' => $pages,
	];
}

function analyticsAdminNumber(int $value): string
{
	return number_format($value, 0, ',', '.');
}

function analyticsAdminChange(int $current, int $previous): string
{
	if ($previous === 0) {
		return $current === 0 ? '0%' : 'Nieuw';
	}
	$change = 100 * ($current - $previous) / $previous;
	return ($change > 0 ? '+' : '') . number_format($change, 1, ',', '.') . '%';
}

$status = '';
$csrf = ensureAdminCsrf();
$storageAvailable = false;
$admin = [];
$reviews = [];
$analyticsTab = isset($_GET['tab']) && is_string($_GET['tab']) && $_GET['tab'] === 'analytics';
$analyticsData = null;
$analyticsCompareData = null;
$analyticsSummary = [];
$analyticsCompareSummary = [];
$analyticsFrom = '';
$analyticsTo = '';
$analyticsCompareFrom = '';
$analyticsCompareTo = '';
$analyticsGranularity = 'day';

if (!$secureTransport) {
	http_response_code(503);
	$status = 'Beheer is alleen beschikbaar via een beveiligde HTTPS-verbinding.';
} else {
	try {
		reviewStorageDirectory();
		$admin = reviewGetAdmin();
		$storageAvailable = true;
	} catch (RuntimeException $exception) {
		error_log('Private review storage is unavailable: ' . $exception->getMessage());
		http_response_code(503);
		$status = 'Beheer is uitgeschakeld omdat er geen veilige opslag buiten de publieke website beschikbaar is. Neem contact op met de hostingbeheerder.';
	}
}

$configured = $storageAvailable && adminConfigured($admin);
$isLoggedIn = $configured &&
	(($_SESSION['review_admin_logged_in'] ?? false) === true) &&
	is_string($admin['session_version'] ?? null) &&
	hash_equals((string) $admin['session_version'], (string) ($_SESSION['review_admin_session_version'] ?? ''));

if ($isLoggedIn) {
	$loginTime = (int) ($_SESSION['review_admin_login_time'] ?? 0);
	if ($loginTime === 0 || time() - $loginTime > 1800) {
		$_SESSION['review_admin_logged_in'] = false;
		$isLoggedIn = false;
		unset($_SESSION['review_admin_login_time']);
		$status = 'Je sessie is verlopen. Meld je opnieuw aan.';
	}
}

if ($storageAvailable && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$postedToken = postedAdminString('csrf_token');
	if (!hash_equals($csrf, $postedToken)) {
		http_response_code(403);
		$status = 'De beveiligingscontrole is mislukt. Vernieuw de pagina.';
	} elseif (isset($_POST['logout'])) {
		$_SESSION = [];
		if (ini_get('session.use_cookies')) {
			$params = session_get_cookie_params();
			setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
		}
		session_destroy();
		header('Location: review-admin.php');
		exit;
	} elseif (postedAdminString('action') === 'request_code' && !$isLoggedIn) {
		try {
			$result = reviewRequestAdminCode(session_id());
			if ($result === 'sent') {
				$status = 'Als de e-mail bezorgd wordt, staat de eenmalige code in de inbox van info@legendsontheroad.be. De code is 10 minuten geldig.';
			} elseif ($result === 'limited') {
				http_response_code(429);
				$status = 'Aanvragen zijn beperkt tot één code per minuut, drie per IP per uur en tien totaal per uur. Probeer het later opnieuw.';
			} else {
				http_response_code(503);
				$status = 'De verificatie-e-mail kon niet worden verstuurd. Probeer het later opnieuw.';
			}
		} catch (RuntimeException $exception) {
			error_log('Admin verification request failed: ' . $exception->getMessage());
			http_response_code(503);
			$status = 'Verificatie kon niet veilig worden verwerkt. Beheer is uitgeschakeld.';
		}
	} elseif (postedAdminString('action') === 'verify_code' && !$isLoggedIn) {
		$password = postedAdminString('password');
		$passwordConfirmation = postedAdminString('password_confirmation');
		if (strlen($password) < 14 || $password !== $passwordConfirmation) {
			http_response_code(422);
			$status = 'Kies een wachtwoord van minimaal 14 tekens en bevestig het correct.';
		} else {
			try {
				$result = reviewCompleteAdminCode(session_id(), postedAdminString('verification_code'), $password);
				if ($result === 'setup_complete' || $result === 'password_reset') {
					session_regenerate_id(true);
					$_SESSION['review_admin_logged_in'] = true;
					$_SESSION['review_admin_login_time'] = time();
					$isLoggedIn = true;
					$admin = reviewGetAdmin();
					$_SESSION['review_admin_session_version'] = (string) ($admin['session_version'] ?? '');
					$configured = true;
					$status = $result === 'setup_complete'
						? 'Je beheerderswachtwoord is ingesteld.'
						: 'Je wachtwoord is opnieuw ingesteld.';
				} elseif ($result === 'wrong_code') {
					http_response_code(401);
					$status = 'De code klopt niet. Controleer de e-mail en probeer opnieuw.';
				} elseif ($result === 'expired') {
					http_response_code(410);
					$status = 'De code is verlopen. Vraag een nieuwe verificatiecode aan.';
				} elseif ($result === 'attempts_exceeded') {
					http_response_code(429);
					$status = 'Het maximumaantal pogingen is bereikt. Vraag later een nieuwe code aan.';
				} elseif ($result === 'weak_password') {
					http_response_code(422);
					$status = 'Kies een wachtwoord van minimaal 14 tekens.';
				} else {
					http_response_code(400);
					$status = 'Deze verificatiecode is ongeldig of hoort niet bij deze sessie. Vraag een nieuwe code aan.';
				}
			} catch (RuntimeException $exception) {
				error_log('Admin verification failed: ' . $exception->getMessage());
				http_response_code(503);
				$status = 'Verificatie kon niet veilig worden opgeslagen. Beheer is uitgeschakeld.';
			}
		}
	} elseif (postedAdminString('action') === 'login' && $configured && !$isLoggedIn) {
		try {
			$result = reviewCheckLogin(postedAdminString('password'));
			if ($result === 'success') {
				session_regenerate_id(true);
				$_SESSION['review_admin_logged_in'] = true;
				$_SESSION['review_admin_login_time'] = time();
				$admin = reviewGetAdmin();
				$_SESSION['review_admin_session_version'] = (string) ($admin['session_version'] ?? '');
				$isLoggedIn = true;
				$status = 'Je bent aangemeld.';
			} elseif ($result === 'locked') {
				http_response_code(429);
				$status = 'Te veel mislukte pogingen. Probeer het over 15 minuten opnieuw.';
			} else {
				http_response_code(401);
				$status = 'Wachtwoord ongeldig.';
			}
		} catch (RuntimeException $exception) {
			error_log('Admin login failed: ' . $exception->getMessage());
			http_response_code(503);
			$status = 'Aanmelden kon niet veilig worden gecontroleerd. Beheer is uitgeschakeld.';
		}
	} elseif ($isLoggedIn) {
		$action = postedAdminString('action');
		$id = postedAdminString('id');
		try {
			if ($action === 'import_analytics_logs') {
				$upload = $_FILES['access_log'] ?? null;
				if (
					!is_array($upload) ||
					!is_int($upload['error'] ?? null) ||
					($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
					!is_string($upload['tmp_name'] ?? null) ||
					!is_uploaded_file($upload['tmp_name'])
				) {
					http_response_code(422);
					$status = 'Kies een geldig accesslogbestand van maximaal 20 MB en probeer opnieuw.';
				} else {
					$result = lotAnalyticsImportAccessLog(
						$upload['tmp_name'],
						postedAdminString('import_from'),
						postedAdminString('import_to')
					);
					$status = analyticsAdminNumber((int) $result['processed']) . ' paginaweergaven geïmporteerd; ' .
						analyticsAdminNumber((int) $result['skipped']) . ' regels overgeslagen. Het originele logbestand is niet bewaard.';
				}
			} elseif (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
				http_response_code(400);
				$status = 'Ongeldige review.';
			} elseif ($action === 'approve') {
				if (reviewSetStatus($id, 'approved')) {
					$status = 'De review is goedgekeurd en wordt nu op de website getoond.';
				} else {
					http_response_code(422);
					$status = 'De review kan niet worden goedgekeurd omdat geregistreerde publicatietoestemming ontbreekt.';
				}
			} elseif ($action === 'reject' && reviewSetStatus($id, 'rejected')) {
				$status = 'De review is geweigerd.';
			} elseif ($action === 'delete' && reviewDelete($id)) {
				$status = 'De review is definitief verwijderd.';
			} elseif ($action === 'save_public_response') {
				$response = trim(str_replace("\r", '', postedAdminString('public_response')));
				$responseLength = preg_match_all('/./us', $response);
				if (
					$responseLength === false ||
					$responseLength > 2000 ||
					strlen($response) > 8000 ||
					preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $response) === 1
				) {
					http_response_code(422);
					$status = 'De openbare reactie mag maximaal 2000 tekens bevatten.';
				} elseif (reviewSetPublicResponse($id, $response)) {
					$status = $response === ''
						? 'De openbare reactie is verwijderd.'
						: 'De openbare reactie is opgeslagen en staat onder de goedgekeurde review.';
				} else {
					http_response_code(400);
					$status = 'Een openbare reactie kan alleen bij een goedgekeurde review worden opgeslagen.';
				}
			} elseif ($action === 'send_private_response') {
				$response = trim(str_replace("\r", '', postedAdminString('private_response')));
				$responseLength = preg_match_all('/./us', $response);
				if (
					$response === '' ||
					$responseLength === false ||
					$responseLength > 2000 ||
					strlen($response) > 8000 ||
					preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $response) === 1
				) {
					http_response_code(422);
					$status = 'Schrijf een privéreactie van maximaal 2000 tekens.';
				} else {
					$targetReview = null;
					foreach (reviewAll() as $candidate) {
						if (($candidate['id'] ?? '') === $id) {
							$targetReview = $candidate;
							break;
						}
					}
					$recipient = is_array($targetReview) &&
						($targetReview['email_reply_consent'] ?? false) === true &&
						is_string($targetReview['email'] ?? null)
						? $targetReview['email']
						: '';
					if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
						http_response_code(400);
						$status = 'Deze reviewer heeft geen geldig e-mailadres opgegeven.';
					} else {
						$reviewerName = is_array($targetReview) && is_string($targetReview['name'] ?? null)
							? $targetReview['name']
							: 'deelnemer';
						$body = 'Dag ' . $reviewerName . ",\r\n\r\n" .
							"Bedankt voor je review van Legends on the Road. Hieronder vind je onze privéreactie:\r\n\r\n" .
							str_replace("\n", "\r\n", $response) . "\r\n\r\n" .
							"Met vriendelijke groet,\r\nLegends on the Road";
						$mailSent = reviewSendEmail($recipient, 'Reactie op jouw review - Legends on the Road', $body);
						if ($mailSent) {
							$status = 'De privéreactie is per e-mail verstuurd.';
							if (!reviewMarkPrivateResponseSent($id)) {
								throw new RuntimeException('The review reply timestamp could not be stored.');
							}
						} else {
							http_response_code(503);
							$status = 'De privéreactie kon niet worden verzonden. Probeer het later opnieuw.';
						}
					}
				}
			} else {
				http_response_code(400);
				$status = 'De actie kon niet worden uitgevoerd.';
			}
		} catch (RuntimeException $exception) {
			error_log('Review administration action failed: ' . $exception->getMessage());
			http_response_code(503);
			$status = 'De wijziging kon niet veilig worden opgeslagen.';
		}
	} else {
		http_response_code(401);
		$status = 'Meld je aan of vraag een e-mailverificatiecode aan.';
	}

	$_SESSION['review_admin_csrf'] = bin2hex(random_bytes(32));
	$csrf = $_SESSION['review_admin_csrf'];
	try {
		$admin = reviewGetAdmin();
		$configured = adminConfigured($admin);
	} catch (RuntimeException $exception) {
		$storageAvailable = false;
		$isLoggedIn = false;
		http_response_code(503);
		$status = 'Veilige opslag is niet beschikbaar. Beheer is uitgeschakeld.';
	}
}

if ($storageAvailable && $isLoggedIn && !$analyticsTab) {
	try {
		$reviews = reviewAll();
	} catch (RuntimeException $exception) {
		$storageAvailable = false;
		$isLoggedIn = false;
		http_response_code(503);
		$status = 'Reviews konden niet veilig worden gelezen. Beheer is uitgeschakeld.';
		error_log('Reviews could not be read: ' . $exception->getMessage());
	}
}

if ($storageAvailable && $isLoggedIn && $analyticsTab) {
	$timezone = new DateTimeZone('Europe/Brussels');
	$today = new DateTimeImmutable('today', $timezone);
	$defaultTo = $today->format('Y-m-d');
	$defaultFrom = $today->modify('-29 days')->format('Y-m-d');
	$queryDate = static function (string $key): string {
		return is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
	};
	$analyticsFrom = $queryDate('from');
	$analyticsTo = $queryDate('to');
	$analyticsGranularity = $queryDate('granularity');
	if (!in_array($analyticsGranularity, ['day', 'week', 'month', 'year'], true)) {
		$analyticsGranularity = 'day';
	}
	if (!lotAnalyticsValidDate($analyticsFrom) || !lotAnalyticsValidDate($analyticsTo) || $analyticsFrom > $analyticsTo) {
		if ($analyticsFrom !== '' || $analyticsTo !== '') {
			http_response_code(422);
			$status = 'De gekozen statistiekperiode is ongeldig; de standaardperiode wordt getoond.';
		}
		$analyticsFrom = $defaultFrom;
		$analyticsTo = $defaultTo;
	}
	$mainStart = new DateTimeImmutable($analyticsFrom, $timezone);
	$mainEnd = new DateTimeImmutable($analyticsTo, $timezone);
	$periodDays = (int) $mainStart->diff($mainEnd)->format('%a') + 1;
	if ($periodDays > 730) {
		http_response_code(422);
		$status = 'Een statistiekperiode mag maximaal twee jaar zijn.';
		$analyticsFrom = $defaultFrom;
		$analyticsTo = $defaultTo;
		$mainStart = new DateTimeImmutable($analyticsFrom, $timezone);
		$periodDays = 30;
	}
	$defaultCompareTo = $mainStart->modify('-1 day');
	$defaultCompareFrom = $defaultCompareTo->modify('-' . max(0, $periodDays - 1) . ' days');
	$analyticsCompareFrom = $queryDate('compare_from');
	$analyticsCompareTo = $queryDate('compare_to');
	if ($analyticsCompareFrom === '' && $analyticsCompareTo === '') {
		$analyticsCompareFrom = $defaultCompareFrom->format('Y-m-d');
		$analyticsCompareTo = $defaultCompareTo->format('Y-m-d');
	}
	if (
		!lotAnalyticsValidDate($analyticsCompareFrom) ||
		!lotAnalyticsValidDate($analyticsCompareTo) ||
		$analyticsCompareFrom > $analyticsCompareTo ||
		(int) (new DateTimeImmutable($analyticsCompareFrom, $timezone))->diff(new DateTimeImmutable($analyticsCompareTo, $timezone))->format('%a') > 730
	) {
		http_response_code(422);
		$status = 'De vergelijkingsperiode is ongeldig; de vorige periode wordt getoond.';
		$analyticsCompareFrom = $defaultCompareFrom->format('Y-m-d');
		$analyticsCompareTo = $defaultCompareTo->format('Y-m-d');
	}
	try {
		$analyticsData = lotAnalyticsReadRange($analyticsFrom, $analyticsTo, $analyticsGranularity);
		$analyticsCompareData = lotAnalyticsReadRange($analyticsCompareFrom, $analyticsCompareTo, $analyticsGranularity);
		$analyticsSummary = analyticsAdminSummary($analyticsData);
		$analyticsCompareSummary = analyticsAdminSummary($analyticsCompareData);
	} catch (RuntimeException $exception) {
		http_response_code(503);
		$status = 'Statistieken konden niet veilig worden geladen. Controleer de private analyticsopslag.';
		error_log('Analytics dashboard read failed: ' . $exception->getMessage());
	}
}

$challenge = $storageAvailable && !$isLoggedIn ? adminChallengeForSession($admin) : null;
$pendingCount = count(array_filter($reviews, static fn(array $review): bool => ($review['status'] ?? '') === 'pending'));
?>
<!doctype html>
<html lang="nl-BE">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<link rel="stylesheet" href="css/style.css?v=11">
	<link rel="stylesheet" href="css/analytics.css?v=1">
	<title><?= isset($_GET['tab']) && $_GET['tab'] === 'analytics' ? 'Bezoekersstatistieken' : 'Reviewbeheer' ?> | Legends on the Road</title>
</head>
<body class="home-page reviews-admin-page">
	<header class="home-header">
		<a class="home-brand" href="index.html">
			<span>Legends on the Road</span>
			<small>Drive – Connect – Remember</small>
		</a>
		<nav class="home-navigation" aria-label="Beheernavigatie">
			<?php if ($isLoggedIn): ?>
				<a href="review-admin.php"<?= !$analyticsTab ? ' aria-current="page"' : '' ?>>Reviewbeheer</a>
				<a href="review-admin.php?tab=analytics"<?= $analyticsTab ? ' aria-current="page"' : '' ?>>Statistieken</a>
			<?php endif; ?>
			<a href="reviews.php">Bekijk reviews</a>
			<a href="index.html">Startpagina</a>
		</nav>
	</header>
	<main>
		<section class="reviews-admin" aria-labelledby="admin-title">
			<p class="home-eyebrow">Beheer</p>
			<h1 id="admin-title"><?= $isLoggedIn ? ($analyticsTab ? 'Bezoekersstatistieken' : 'Reviewoverzicht') : 'Beveiligde toegang' ?></h1>
			<?php if ($status !== ''): ?>
				<p class="contact-form-status" role="status"><?= escapeAdmin($status) ?></p>
			<?php endif; ?>

			<?php if (!$secureTransport): ?>
				<p class="reviews-admin-intro">Open deze beheerpagina via HTTPS. Aanmeld- en verificatieformulieren worden via een onbeveiligde verbinding niet getoond.</p>
			<?php elseif (!$storageAvailable): ?>
				<p class="reviews-admin-intro">Er zijn geen installatie- of wachtwoordformulieren actief. De opslag moet eerst veilig beschikbaar zijn buiten de publieke webmap.</p>
			<?php elseif (!$isLoggedIn): ?>
				<?php if (!$configured): ?>
					<p class="reviews-admin-intro">We sturen een eenmalige code naar info@legendsontheroad.be om te controleren dat jij de mailbox beheert. De code verloopt na 10 minuten.</p>
				<?php endif; ?>

				<?php if ($challenge !== null): ?>
					<form class="contact-form reviews-admin-form" method="post">
						<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
						<input type="hidden" name="action" value="verify_code">
						<label for="verification-code">Eenmalige code uit de e-mail</label>
						<input id="verification-code" name="verification_code" type="text" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="one-time-code" required>
						<label for="new-password"><?= $configured ? 'Nieuw wachtwoord (minimaal 14 tekens)' : 'Beheerderswachtwoord (minimaal 14 tekens)' ?></label>
						<input id="new-password" name="password" type="password" minlength="14" autocomplete="new-password" required>
						<label for="password-confirmation">Herhaal wachtwoord</label>
						<input id="password-confirmation" name="password_confirmation" type="password" minlength="14" autocomplete="new-password" required>
						<button class="home-button" type="submit"><?= $configured ? 'Wachtwoord herstellen' : 'Wachtwoord instellen' ?> <span aria-hidden="true">›</span></button>
					</form>
					<p class="review-guidance">Een code kan maximaal vijf keer worden geprobeerd. Vraag niet herhaaldelijk nieuwe codes aan.</p>
				<?php elseif (!$configured): ?>
					<form class="contact-form reviews-admin-form" method="post">
						<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
						<input type="hidden" name="action" value="request_code">
						<button class="home-button" type="submit">Stuur verificatiecode <span aria-hidden="true">›</span></button>
					</form>
				<?php else: ?>
					<form class="contact-form reviews-admin-form" method="post">
						<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
						<input type="hidden" name="action" value="login">
						<label for="login-password">Beheerwachtwoord</label>
						<input id="login-password" name="password" type="password" autocomplete="current-password" required>
						<button class="home-button" type="submit">Aanmelden <span aria-hidden="true">›</span></button>
					</form>
					<details class="reviews-password-reset">
						<summary>Wachtwoord vergeten?</summary>
						<p class="reviews-admin-intro">Een herstelcode wordt naar info@legendsontheroad.be gestuurd.</p>
						<form class="contact-form reviews-admin-form" method="post">
							<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
							<input type="hidden" name="action" value="request_code">
							<button class="admin-action" type="submit">Stuur herstelcode</button>
						</form>
					</details>
				<?php endif; ?>
			<?php else: ?>
				<?php if ($analyticsTab): ?>
					<?php
					$current = analyticsAdminSummary($analyticsSummary);
					$previous = analyticsAdminSummary($analyticsCompareSummary);
					$chartRows = [];
					foreach (is_array($analyticsData['series'] ?? null) ? $analyticsData['series'] : [] as $entry) {
						if (is_array($entry)) {
							$chartRows[] = $entry;
						}
					}
					$maxChart = 1;
					foreach ($chartRows as $row) {
						$maxChart = max($maxChart, (int) ($row['visits'] ?? 0), (int) ($row['pageviews'] ?? 0));
					}
					$plotLeft = 58;
					$plotTop = 18;
					$plotWidth = 790;
					$plotHeight = 190;
					$makePoints = static function (string $metric) use ($chartRows, $maxChart, $plotLeft, $plotTop, $plotWidth, $plotHeight): string {
						$points = [];
						$lastIndex = max(1, count($chartRows) - 1);
						foreach ($chartRows as $index => $row) {
							$x = $plotLeft + $plotWidth * $index / $lastIndex;
							$y = $plotTop + $plotHeight - $plotHeight * (int) ($row[$metric] ?? 0) / $maxChart;
							$points[] = number_format($x, 2, '.', '') . ',' . number_format($y, 2, '.', '');
						}
						return implode(' ', $points);
					};
					$sourceLabels = [
						'instagram' => 'Instagram',
						'facebook' => 'Facebook',
						'google' => 'Google',
						'direct' => 'Rechtstreeks / onbekend',
						'other' => 'Andere websites',
					];
					$deviceLabels = [
						'smartphone' => 'Smartphone',
						'tablet' => 'Tablet',
						'desktop' => 'Computer',
					];
					$pageLabels = [
						'/' => 'Startpagina',
						'/blossom-trail.html' => 'Blossom Trail',
						'/blossom-trail-video.html' => 'Blossom Trail-video',
						'/golden-leaves-tour.html' => 'Golden Leaves Tour',
						'/vorige-rallys.html' => 'Mooie herinneringen',
						'/rally-photos.html' => 'Rallyfoto’s',
						'/reviews.php' => 'Reviews',
						'/contact.php' => 'Contact',
						'/privacyverklaring.html' => 'Privacyverklaring',
					];
					$todayLimit = (new DateTimeImmutable('today', new DateTimeZone('Europe/Brussels')))->format('Y-m-d');
					?>
					<div class="analytics-admin">
						<div class="reviews-admin-toolbar">
							<p><strong>Statistieken</strong> · totalen zonder bezoekersprofielen</p>
							<form method="post">
								<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
								<button class="admin-link-button" type="submit" name="logout" value="1">Afmelden</button>
							</form>
						</div>
						<p class="analytics-admin-intro">Paginaweergaven komen uit accesslogs die hier momenteel handmatig worden geïmporteerd; automatische verwerking hangt af van de hostingmogelijkheden. Inschrijfklikken worden automatisch via een eerste-partijverzoek geteld. De applicatie bewaart alleen dagtotalen, geen IP-adressen, User-Agents, verwijzers, cookies of bezoekers-ID’s. De hostingprovider kan netwerkgegevens wel in zijn eigen accesslogs verwerken.</p>

						<form class="analytics-filter" method="get" action="review-admin.php" aria-label="Statistiekperiode kiezen">
							<input type="hidden" name="tab" value="analytics">
							<div class="analytics-filter-grid">
								<label>Van
									<input type="date" name="from" value="<?= escapeAdmin($analyticsFrom) ?>" required>
								</label>
								<label>Tot en met
									<input type="date" name="to" value="<?= escapeAdmin($analyticsTo) ?>" required>
								</label>
								<label>Vergelijk van
									<input type="date" name="compare_from" value="<?= escapeAdmin($analyticsCompareFrom) ?>" required>
								</label>
								<label>Vergelijk tot en met
									<input type="date" name="compare_to" value="<?= escapeAdmin($analyticsCompareTo) ?>" required>
								</label>
								<label>Weergave
									<select name="granularity">
										<option value="day"<?= $analyticsGranularity === 'day' ? ' selected' : '' ?>>Per dag</option>
										<option value="week"<?= $analyticsGranularity === 'week' ? ' selected' : '' ?>>Per week</option>
										<option value="month"<?= $analyticsGranularity === 'month' ? ' selected' : '' ?>>Per maand</option>
										<option value="year"<?= $analyticsGranularity === 'year' ? ' selected' : '' ?>>Per jaar</option>
									</select>
								</label>
								<button class="analytics-submit" type="submit">Periodes vergelijken</button>
							</div>
						</form>

						<div class="analytics-kpis" aria-label="Kerncijfers voor <?= escapeAdmin($analyticsFrom) ?> tot <?= escapeAdmin($analyticsTo) ?>">
							<article class="analytics-kpi"><span>Bezoekstarts*</span><strong><?= analyticsAdminNumber($current['visits']) ?></strong><small>Vergelijking: <?= analyticsAdminChange($current['visits'], $previous['visits']) ?></small></article>
							<article class="analytics-kpi"><span>Paginaweergaven</span><strong><?= analyticsAdminNumber($current['pageviews']) ?></strong><small>Vergelijking: <?= analyticsAdminChange($current['pageviews'], $previous['pageviews']) ?></small></article>
							<article class="analytics-kpi"><span>Blossom Trail-pagina</span><strong><?= analyticsAdminNumber((int) ($current['pages']['/blossom-trail.html'] ?? 0)) ?></strong><small>Paginaweergaven</small></article>
							<article class="analytics-kpi"><span>Inschrijfklikken</span><strong><?= analyticsAdminNumber($current['signup_clicks']) ?></strong><small>Dagtotalen, zonder bezoekers-ID</small></article>
						</div>

						<section class="analytics-panel" aria-labelledby="analytics-chart-title">
							<h2 id="analytics-chart-title">Bezoeken en paginaweergaven</h2>
							<div class="analytics-chart-legend"><span>Bezoekstarts</span><span>Paginaweergaven</span></div>
							<svg class="analytics-chart" viewBox="0 0 900 250" role="img" aria-labelledby="analytics-chart-title analytics-chart-description">
								<desc id="analytics-chart-description">Grafiek van bezoekstarts en paginaweergaven voor de gekozen periode.</desc>
								<line class="chart-grid" x1="<?= $plotLeft ?>" y1="<?= $plotTop ?>" x2="<?= $plotLeft + $plotWidth ?>" y2="<?= $plotTop ?>"></line>
								<line class="chart-grid" x1="<?= $plotLeft ?>" y1="<?= $plotTop + $plotHeight / 2 ?>" x2="<?= $plotLeft + $plotWidth ?>" y2="<?= $plotTop + $plotHeight / 2 ?>"></line>
								<line class="chart-grid" x1="<?= $plotLeft ?>" y1="<?= $plotTop + $plotHeight ?>" x2="<?= $plotLeft + $plotWidth ?>" y2="<?= $plotTop + $plotHeight ?>"></line>
								<text class="chart-label" x="4" y="<?= $plotTop + 4 ?>"><?= analyticsAdminNumber($maxChart) ?></text>
								<text class="chart-label" x="4" y="<?= $plotTop + $plotHeight / 2 + 4 ?>"><?= analyticsAdminNumber((int) round($maxChart / 2)) ?></text>
								<text class="chart-label" x="4" y="<?= $plotTop + $plotHeight + 4 ?>">0</text>
								<?php if ($chartRows !== []): ?>
									<polyline class="chart-visits" points="<?= escapeAdmin($makePoints('visits')) ?>"></polyline>
									<polyline class="chart-pageviews" points="<?= escapeAdmin($makePoints('pageviews')) ?>"></polyline>
									<?php $labelStep = max(1, (int) ceil(count($chartRows) / 6)); ?>
									<?php foreach ($chartRows as $index => $row): ?>
										<?php if ($index % $labelStep === 0 || $index === count($chartRows) - 1): ?>
											<?php $labelX = $plotLeft + $plotWidth * $index / max(1, count($chartRows) - 1); ?>
											<text class="chart-label" x="<?= number_format($labelX, 2, '.', '') ?>" y="238" text-anchor="middle"><?= escapeAdmin((string) ($row['label'] ?? '')) ?></text>
										<?php endif; ?>
									<?php endforeach; ?>
								<?php endif; ?>
							</svg>
							<div class="analytics-table-wrap">
								<table class="analytics-table">
									<thead><tr><th>Periode</th><th>Bezoekstarts</th><th>Paginaweergaven</th><th>Inschrijfklikken</th></tr></thead>
									<tbody>
										<?php foreach ($chartRows as $row): ?>
											<tr>
												<td><?= escapeAdmin((string) ($row['label'] ?? '')) ?></td>
												<td><?= analyticsAdminNumber((int) ($row['visits'] ?? 0)) ?></td>
												<td><?= analyticsAdminNumber((int) ($row['pageviews'] ?? 0)) ?></td>
												<td><?= analyticsAdminNumber((int) ($row['signup_clicks'] ?? 0)) ?></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						</section>

						<div class="analytics-tables">
							<section class="analytics-panel" aria-labelledby="analytics-pages-title">
								<h2 id="analytics-pages-title">Meest bekeken pagina’s</h2>
								<div class="analytics-table-wrap"><table class="analytics-table">
									<thead><tr><th>Pagina</th><th>Weergaven</th></tr></thead>
									<tbody>
										<?php if ($current['pages'] === []): ?>
											<tr><td colspan="2">Nog geen statistieken in deze periode.</td></tr>
										<?php else: ?>
											<?php foreach (array_slice($current['pages'], 0, 7, true) as $pagePath => $views): ?>
												<tr><td><?= escapeAdmin($pageLabels[$pagePath] ?? (string) $pagePath) ?></td><td><?= analyticsAdminNumber((int) $views) ?></td></tr>
											<?php endforeach; ?>
										<?php endif; ?>
									</tbody>
								</table></div>
							</section>
							<section class="analytics-panel" aria-labelledby="analytics-sources-title">
								<h2 id="analytics-sources-title">Herkomst van bezoekstarts</h2>
								<div class="analytics-table-wrap"><table class="analytics-table">
									<thead><tr><th>Bron</th><th>Aantal</th></tr></thead>
									<tbody>
										<?php foreach ($sourceLabels as $source => $label): ?>
											<tr><td><?= escapeAdmin($label) ?></td><td><?= analyticsAdminNumber((int) ($current['sources'][$source] ?? 0)) ?></td></tr>
										<?php endforeach; ?>
									</tbody>
								</table></div>
							</section>
							<section class="analytics-panel" aria-labelledby="analytics-devices-title">
								<h2 id="analytics-devices-title">Apparaatverdeling</h2>
								<div class="analytics-table-wrap"><table class="analytics-table">
									<thead><tr><th>Apparaat</th><th>Bezoekstarts</th></tr></thead>
									<tbody>
										<?php foreach ($deviceLabels as $device => $label): ?>
											<tr><td><?= escapeAdmin($label) ?></td><td><?= analyticsAdminNumber((int) ($current['devices'][$device] ?? 0)) ?></td></tr>
										<?php endforeach; ?>
									</tbody>
								</table></div>
							</section>
							<section class="analytics-panel" aria-labelledby="analytics-comparison-title">
								<h2 id="analytics-comparison-title">Vergelijking met vorige periode</h2>
								<div class="analytics-comparison">
									<article><span>Bezoekstarts</span><strong><?= analyticsAdminNumber($previous['visits']) ?> · <?= analyticsAdminChange($current['visits'], $previous['visits']) ?></strong></article>
									<article><span>Paginaweergaven</span><strong><?= analyticsAdminNumber($previous['pageviews']) ?> · <?= analyticsAdminChange($current['pageviews'], $previous['pageviews']) ?></strong></article>
									<article><span>Inschrijfklikken</span><strong><?= analyticsAdminNumber($previous['signup_clicks']) ?> · <?= analyticsAdminChange($current['signup_clicks'], $previous['signup_clicks']) ?></strong></article>
									<article><span>Vergelijkingsperiode</span><strong><?= escapeAdmin($analyticsCompareFrom) ?> – <?= escapeAdmin($analyticsCompareTo) ?></strong></article>
								</div>
							</section>
						</div>

						<p class="analytics-note"><strong>Privacy en meetmethode:</strong> er worden geen analyticscookies, browseropslag, bezoekers-ID’s of fingerprints gebruikt. Een klik op een Jotform-inschrijflink verstuurt een eerste-partij-POST zonder cookies of verwijzer; de applicatie bewaart alleen het dagtotaal en koppelt klikken niet aan bezoekers. Paginaweergaven komen voorlopig uit handmatig geïmporteerde accesslogs. De importer bewaart alleen totalen per dag, pagina, broncategorie en apparaatcategorie; een bezoekstart is een benadering en bezoeken worden niet aan elkaar gekoppeld. IP-adressen, User-Agents en verwijzers worden niet in de analyticsbestanden opgeslagen, maar kunnen in hostinglogs voorkomen. Nieuwe dagtotalen worden bij de eerstvolgende statistiek- of klikverwerking opgeschoond zodra ze ouder zijn dan 14 maanden; statistiekbestanden van vóór de activering worden niet automatisch verwijderd.</p>

						<section class="analytics-import" aria-labelledby="analytics-import-title">
							<h2 id="analytics-import-title">Historische hostinglogs importeren</h2>
							<p>Importeer alleen niet-overlappende Nginx/Apache combined accesslogs. Het aangeleverde bestand wordt tijdelijk verwerkt en niet door de statistiekmodule opgeslagen; de import telt alleen bekende HTML-pagina’s. IP-adressen en volledige User-Agent-/verwijzerwaarden worden niet bewaard. Historische logs kunnen geen inschrijfknoppen betrouwbaar meten.</p>
							<form class="analytics-import-form" method="post" enctype="multipart/form-data">
								<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
								<input type="hidden" name="action" value="import_analytics_logs">
								<input type="hidden" name="MAX_FILE_SIZE" value="20971520">
								<label>Accesslogbestand (.log of .txt)
									<input type="file" name="access_log" accept=".log,.txt,text/plain" required>
								</label>
								<label>Vanaf
									<input type="date" name="import_from" min="2026-11-11" max="<?= escapeAdmin($todayLimit) ?>" value="2026-11-11" required>
								</label>
								<label>Tot en met
									<input type="date" name="import_to" min="2026-11-11" max="<?= escapeAdmin($todayLimit) ?>" value="<?= escapeAdmin($todayLimit) ?>" required>
								</label>
								<button class="analytics-submit" type="submit">Logs importeren</button>
							</form>
						</section>
					</div>
				<?php else: ?>
				<div class="reviews-admin-toolbar">
					<p><strong><?= count($reviews) ?></strong> reviews · <strong><?= $pendingCount ?></strong> in afwachting</p>
					<form method="post">
						<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
						<button class="admin-link-button" type="submit" name="logout" value="1">Afmelden</button>
					</form>
				</div>
				<?php if ($reviews === []): ?>
					<p class="reviews-admin-empty">Er zijn nog geen inzendingen.</p>
				<?php else: ?>
					<div class="review-admin-list">
						<?php foreach ($reviews as $review): ?>
							<?php
							$reviewId = is_string($review['id'] ?? null) ? $review['id'] : '';
							$reviewEmail = ($review['email_reply_consent'] ?? false) === true && is_string($review['email'] ?? null)
								? $review['email']
								: '';
							$publicationConsentAt = is_string($review['publication_consent_at'] ?? null)
								? $review['publication_consent_at']
								: '';
							$publicResponse = is_string($review['public_response'] ?? null) ? $review['public_response'] : '';
							?>
							<article class="review-admin-card" data-status="<?= escapeAdmin((string) $review['status']) ?>">
								<div class="review-admin-card-heading">
									<div>
										<span class="review-admin-status status-<?= escapeAdmin((string) $review['status']) ?>"><?= escapeAdmin((string) $review['status']) ?></span>
										<h2><?= escapeAdmin((string) $review['name']) ?></h2>
									</div>
									<div class="review-admin-stars" aria-label="<?= (int) $review['rating'] ?> van 5 sterren">
										<?php for ($star = 1; $star <= 5; $star++): ?>
											<span<?= $star <= (int) $review['rating'] ? ' class="is-filled"' : '' ?>>★</span>
										<?php endfor; ?>
									</div>
								</div>
								<p class="review-admin-text"><?= nl2br(escapeAdmin((string) $review['text'])) ?></p>
								<?php if ($reviewEmail !== ''): ?>
									<p class="review-admin-email"><strong>E-mailadres (privé):</strong> <?= escapeAdmin($reviewEmail) ?></p>
								<?php endif; ?>
								<p class="review-admin-date">
									<?php if (reviewHasPublicationConsent($review)): ?>
										Publicatietoestemming vastgelegd: <?= escapeAdmin($publicationConsentAt) ?> (versie <?= (int) $review['publication_consent_version'] ?>)
									<?php else: ?>
										Geen publicatietoestemming geregistreerd; goedkeuring is geblokkeerd. Controleer een eventuele bestaande publicatie afzonderlijk.
									<?php endif; ?>
								</p>
								<p class="review-admin-date"><?= escapeAdmin((string) $review['created_at']) ?></p>
								<div class="review-admin-actions">
									<?php if (($review['status'] ?? '') !== 'approved'): ?>
										<form method="post">
											<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
											<input type="hidden" name="action" value="approve">
											<input type="hidden" name="id" value="<?= escapeAdmin((string) $review['id']) ?>">
											<button class="admin-action approve" type="submit">Goedkeuren</button>
										</form>
									<?php endif; ?>
									<?php if (($review['status'] ?? '') !== 'rejected'): ?>
										<form method="post">
											<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
											<input type="hidden" name="action" value="reject">
											<input type="hidden" name="id" value="<?= escapeAdmin((string) $review['id']) ?>">
											<button class="admin-action reject" type="submit">Weigeren</button>
										</form>
									<?php endif; ?>
									<form method="post" onsubmit="return confirm('Deze review definitief verwijderen?');">
										<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
										<input type="hidden" name="action" value="delete">
										<input type="hidden" name="id" value="<?= escapeAdmin($reviewId) ?>">
										<button class="admin-action delete" type="submit">Verwijderen</button>
									</form>
								</div>
								<?php if (($review['status'] ?? '') === 'approved'): ?>
									<form class="review-admin-reply-form" method="post">
										<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
										<input type="hidden" name="action" value="save_public_response">
										<input type="hidden" name="id" value="<?= escapeAdmin($reviewId) ?>">
										<label for="public-response-<?= escapeAdmin($reviewId) ?>">Openbare reactie op de website</label>
										<textarea id="public-response-<?= escapeAdmin($reviewId) ?>" name="public_response" rows="4" maxlength="2000"><?= escapeAdmin($publicResponse) ?></textarea>
										<button class="admin-action approve" type="submit">Openbare reactie opslaan</button>
									</form>
								<?php endif; ?>
								<?php if (filter_var($reviewEmail, FILTER_VALIDATE_EMAIL) !== false): ?>
									<form class="review-admin-reply-form" method="post">
										<input type="hidden" name="csrf_token" value="<?= escapeAdmin($csrf) ?>">
										<input type="hidden" name="action" value="send_private_response">
										<input type="hidden" name="id" value="<?= escapeAdmin($reviewId) ?>">
										<label for="private-response-<?= escapeAdmin($reviewId) ?>">Privéreactie per e-mail</label>
										<textarea id="private-response-<?= escapeAdmin($reviewId) ?>" name="private_response" rows="4" maxlength="2000" required></textarea>
										<button class="admin-action approve" type="submit">Verstuur privéreactie</button>
									</form>
								<?php endif; ?>
							</article>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
		</section>
	</main>
	<footer class="home-footer">
		<a class="home-footer-brand" href="index.html">Legends on the Road</a>
		<span>© 2026 Legends on the Road</span>
	</footer>
</body>
</html>
