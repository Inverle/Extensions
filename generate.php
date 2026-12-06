#!/usr/bin/env php
<?php

// ------------------- //
// Prepare environment //
// ------------------- //
const VERSION = 0.1;
const TYPE_GIT = 'git';
/** The official extensions are read from the `xExtension-*` directories of this repository */
const OFFICIAL_URL = 'https://github.com/FreshRSS/Extensions';
const PARALLEL_FETCHES = 8;
const FETCH_ATTEMPTS = 3;
/** Seconds for each attempt to fetch a repository */
const FETCH_TIMEOUT = 60;
/** Bytes of any file written by Git, e.g. the downloaded pack of a repository */
const MAX_DOWNLOAD_SIZE = 100 * 1024 * 1024;
/** Bytes and number of files checked out from the listed directories of a repository */
const MAX_CHECKOUT_SIZE = 20 * 1024 * 1024;
const MAX_CHECKOUT_FILES = 2000;
const MAX_METADATA_SIZE = 64 * 1024;
/**
 * Versions (`version`, and the minimum FreshRSS version `compatibility`) are compared by FreshRSS with `version_compare()`:
 * numbers separated by dots, optionally followed by a suffix that `version_compare()` understands and an optional number,
 * e.g. `1.2.3`, `1.0-dev`, `2.0.0-beta.2`, `1.0RC1`, `1.0-pl1`
 */
const VERSION_PATTERN = '/^[0-9]+(\.[0-9]+)*([-_.]?(dev|alpha|a|beta|b|RC|rc|pl|p)([-_.]?[0-9]+)?)?$/D';
const MAX_VERSION_LENGTH = 32;
/** Seconds for PHPStan to analyse all the extensions */
const PHPSTAN_TIMEOUT = 600;

/**
 * A process running in the background, with a timeout
 */
final class Process {
	/** @var resource */
	private $process;
	/** @var array<int,resource> */
	private array $pipes;
	private float $start;
	private ?int $exitCode = null;
	public string $output = '';
	/** End of the error output */
	public string $error = '';
	public bool $timedOut = false;

	/**
	 * @param list<string> $command
	 * @param array<string,string>|null $environment
	 */
	public function __construct(array $command, private readonly int $timeout, ?array $environment = null) {
		$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
		if (!is_resource($process)) {
			throw new RuntimeException('Cannot run ' . $command[0]);
		}
		$this->process = $process;
		$this->pipes = $pipes;
		foreach ($this->pipes as $pipe) {
			stream_set_blocking($pipe, false);
		}
		$this->start = microtime(true);
	}

	/**
	 * @return int|null The exit code once the process has ended (-1 when killed after its timeout), or null while it runs
	 */
	public function poll(): ?int {
		if ($this->exitCode !== null) {
			return $this->exitCode;
		}
		$this->read();
		$status = proc_get_status($this->process);
		if ($status['running']) {
			if (microtime(true) - $this->start < $this->timeout) {
				return null;
			}
			proc_terminate($this->process, 9);
			$this->timedOut = true;
		}
		$this->read();
		foreach ($this->pipes as $pipe) {
			fclose($pipe);
		}
		proc_close($this->process);
		$this->exitCode = $this->timedOut ? -1 : $status['exitcode'];
		return $this->exitCode;
	}

	public function wait(): int {
		while (true) {
			$exitCode = $this->poll();
			if ($exitCode !== null) {
				return $exitCode;
			}
			usleep(50_000);
		}
	}

	private function read(): void {
		$this->output .= stream_get_contents($this->pipes[1]) ?: '';
		$this->error = substr($this->error . (stream_get_contents($this->pipes[2]) ?: ''), -4096);
	}
}

/**
 * Text from an untrusted source, on one line and without control characters,
 * so that it cannot contain e.g. terminal escape sequences or GitHub Actions workflow commands
 */
function printable(string $text): string {
	return mb_strimwidth(plainText($text), 0, 500, '…');
}

/** Text on one line, without control characters nor invalid UTF-8 */
function plainText(string $text): string {
	return trim(preg_replace('/\p{Cc}+/u', ' ', mb_scrub($text, 'UTF-8')) ?? '');
}

/**
 * Run Git without the configuration of the machine and of the user (e.g. credentials, URL rewriting, hooks, filters such as Git LFS),
 * only over HTTPS, with a minimum speed, and with a maximum size of the files it writes and of its memory (when supported)
 * @param list<string> $arguments
 */
function git(array $arguments, int $timeout = FETCH_TIMEOUT): Process {
	$environment = array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'GIT_'), ARRAY_FILTER_USE_KEY);
	$environment = ['GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_TERMINAL_PROMPT' => '0'] + $environment;
	$limits = 'ulimit -f ' . intdiv(MAX_DOWNLOAD_SIZE, 512) . ' && { ulimit -v 2097152 2>/dev/null || true; }';	// 512-byte blocks, KiB
	return new Process(['sh', '-c', $limits . ' && exec "$@"', 'sh', 'git',
		'-c', 'protocol.allow=never', '-c', 'protocol.https.allow=always',
		'-c', 'http.lowSpeedLimit=1000', '-c', 'http.lowSpeedTime=20', ...$arguments], $timeout, $environment);
}

/**
 * Check out the listed directories of a cloned repository, if they are not too big
 * @param list<string> $directories
 * @throws RuntimeException
 */
function checkoutDirectories(string $path, array $directories): void {
	$directories = in_array('.', $directories, true) ? [] : $directories;
	$process = git(['-C', $path, 'ls-tree', '-r', '-l', '-z', 'HEAD', '--', ...$directories]);
	if ($process->wait() !== 0) {
		throw new RuntimeException(printable($process->error));
	}
	$files = 0;
	$size = 0;
	$found = [];
	foreach (explode("\0", $process->output) as $entry) {
		if (preg_match('%^[0-7]+ blob [0-9a-f]+ +([0-9]+)\t(.*)$%s', $entry, $matches) === 1) {
			$files++;
			$size += (int)$matches[1];
			foreach ($directories as $directory) {
				if (str_starts_with($matches[2], $directory . '/')) {
					$found[$directory] = true;
				}
			}
		}
	}
	if ($files > MAX_CHECKOUT_FILES || $size > MAX_CHECKOUT_SIZE) {
		throw new RuntimeException("Too big: {$files} files, {$size} bytes");
	}
	// The other directories, not found, are reported by the absence of their metadata.json
	$directories = $directories === [] ? ['.'] : array_keys($found);
	if ($directories !== [] && git(['-C', $path, 'checkout', '--quiet', 'HEAD', '--', ...$directories])->wait() !== 0) {
		throw new RuntimeException('Checkout failed');
	}
}

/**
 * Clone the repositories in parallel, each with a timeout and retries, and check out their listed directories
 * @param array<string,array{url:string,directories:list<string>}> $repositories Repositories, by name of their directory in $folder
 * @return array{errors:array<string,string>,retried:int} Error of each repository that could not be fetched, and number of repositories fetched after a retry
 */
function fetchRepositories(array $repositories, string $folder): array {
	$urls = array_map(static fn(array $repository): string => $repository['url'], $repositories);
	$queue = array_map(static fn(): float => 0.0, $urls);	// Time of the next attempt of each repository
	/** @var array<string,int> $attempts */
	$attempts = [];
	/** @var array<string,Process> $running */
	$running = [];
	$errors = [];
	$retried = 0;
	while ($queue !== [] || $running !== []) {
		foreach ($queue as $key => $time) {
			if (count($running) >= PARALLEL_FETCHES) {
				break;
			}
			if ($time <= microtime(true)) {
				unset($queue[$key]);
				$attempts[$key] = ($attempts[$key] ?? 0) + 1;
				exec('rm -rf -- ' . escapeshellarg("{$folder}/{$key}"));
				// Symbolic links are checked out as plain files, e.g. so that they cannot point PHPStan or `metadata.json` to files of the machine
				$running[$key] = git(['clone', '--quiet', '--no-checkout', '--single-branch', '--depth=1', '--no-tags', '--config', 'core.symlinks=false',
					'--', $urls[$key], "{$folder}/{$key}"]);
			}
		}
		usleep(100_000);
		foreach ($running as $key => $process) {
			$exitCode = $process->poll();
			if ($exitCode === null) {
				continue;
			}
			unset($running[$key]);
			if ($exitCode === 0) {
				try {
					checkoutDirectories("{$folder}/{$key}", $repositories[$key]['directories']);
				} catch (RuntimeException $exception) {
					echo 'Failed ', $urls[$key], ': ', $exception->getMessage(), PHP_EOL;
					$errors[$key] = $exception->getMessage();
					continue;
				}
				echo 'Fetched ', $urls[$key], $attempts[$key] > 1 ? " (attempt {$attempts[$key]})" : '', PHP_EOL;
				$retried += $attempts[$key] > 1 ? 1 : 0;
				continue;
			}
			$error = $process->timedOut ? 'timeout after ' . FETCH_TIMEOUT . ' s' : printable($process->error);
			if (str_contains($error, 'index-pack')) {
				$error .= ' (more than ' . MAX_DOWNLOAD_SIZE . ' bytes?)';
			}
			if ($attempts[$key] < FETCH_ATTEMPTS) {
				echo 'Retrying ', $urls[$key], ' after: ', $error, PHP_EOL;
				$queue[$key] = microtime(true) + 10 * $attempts[$key];
			} else {
				echo 'Failed ', $urls[$key], ': ', $error, PHP_EOL;
				$errors[$key] = $error;
			}
		}
	}
	return ['errors' => $errors, 'retried' => $retried];
}

/** Only HTTPS, without credentials, query, nor anything that Git or a shell could read as an option or a special character */
function isRepositoryUrl(string $url): bool {
	return preg_match('%^https://[a-zA-Z0-9.-]+(:[0-9]+)?/[a-zA-Z0-9._~/-]+$%D', $url) === 1;
}

/** `.` for the root of a repository, or a relative path without any hidden directory (e.g. `.git`) nor `..` */
function isValidDirectory(string $directory): bool {
	return $directory === '.' || preg_match('%^[a-zA-Z0-9_][a-zA-Z0-9._-]*(/[a-zA-Z0-9_][a-zA-Z0-9._-]*)*$%D', $directory) === 1;
}

/**
 * Validate an entry of `repositories.json`
 * @return array{url:string,directories:list<string>}|string The repository, or why the entry is invalid
 */
function readRepository(mixed $repository): array|string {
	if (!is_array($repository) || !is_string($url = $repository['url'] ?? null)) {
		return 'no URL';
	}
	if (!isRepositoryUrl($url)) {
		return 'invalid URL ' . printable($url);
	}
	if (($repository['type'] ?? null) !== TYPE_GIT) {
		return "unsupported type for {$url}";
	}
	// Only the listed directories are read (`.` for an extension at the root of its repository),
	// so that a new extension added to a repository is not listed without a review
	$directories = $repository['directories'] ?? null;
	if (!is_array($directories) || !array_is_list($directories) || $directories === []) {
		return "missing or empty directories for {$url}";
	}
	$validDirectories = [];
	foreach ($directories as $directory) {
		if (!is_string($directory) || !isValidDirectory($directory)) {
			return "invalid directory for {$url}";
		}
		$validDirectories[] = $directory;
	}
	return ['url' => $url, 'directories' => $validDirectories];
}

/**
 * The content of the `metadata.json` file of a directory, if it is a JSON object, not too big, and not a symbolic link
 * @return array<mixed>|null
 */
function readMetadata(string $path): ?array {
	$file = $path . '/metadata.json';
	if (is_link($path) || is_link($file) || !is_file($file) || filesize($file) > MAX_METADATA_SIZE) {
		return null;
	}
	try {
		$metadata = json_decode(file_get_contents($file, length: MAX_METADATA_SIZE) ?: '', true, 8, JSON_THROW_ON_ERROR);
	} catch (JsonException $exception) {
		return null;
	}
	return is_array($metadata) ? $metadata : null;
}

/** Plain text, encoded for HTML */
function sanitizeText(mixed $text): string {
	return is_string($text) ? htmlspecialchars(plainText($text), ENT_QUOTES, 'UTF-8') : '';
}

/** An absolute http(s) URL */
function isWebUrl(string $url): bool {
	return preg_match('%^https?://[^\s/?#]+([/?#]\S*)?$%iD', $url) === 1 && parse_url($url, PHP_URL_HOST) != '';
}

/**
 * HTML of the description of an extension, made only of plain text and of links to http(s) URLs without any other attribute.
 * The HTML is generated from the parsed text and links, so that the parser cannot be tricked into returning anything else.
 */
function sanitizeDescription(string $html): string {
	$html = plainText($html);
	$document = new DOMDocument();
	if ($html === '' || !$document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
		LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
		return '';
	}
	$body = $document->getElementsByTagName('body')->item(0);
	return $body === null ? '' : trim(preg_replace('/\s+/', ' ', sanitizeNodes($body)) ?? '');
}

function sanitizeNodes(DOMNode $parent): string {
	$html = '';
	foreach ($parent->childNodes as $node) {
		if ($node instanceof DOMText) {	// Including CDATA
			$html .= htmlspecialchars($node->data, ENT_QUOTES, 'UTF-8');
		} elseif ($node instanceof DOMElement && !in_array(strtolower($node->tagName), ['script', 'style', 'template'], true)) {
			$href = trim($node->getAttribute('href'));
			$text = htmlspecialchars(trim($node->textContent), ENT_QUOTES, 'UTF-8');
			if (strtolower($node->tagName) === 'a' && isWebUrl($href) && $text !== '') {
				$html .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>';
			} else {
				$html .= sanitizeNodes($node);
			}
		}
	}
	return $html;
}

/**
 * Entry of an extension in extensions.json, with only the expected keys, as plain text encoded for HTML,
 * except the description, in which links are kept (to be rendered by FreshRSS)
 * @param array<mixed> $metadata
 * @return array<string,string>
 */
function extensionEntry(array $metadata, string $url, string $directory): array {
	$version = $metadata['version'] ?? '';
	$entry = [
		'name' => sanitizeText($metadata['name'] ?? ''),
		'author' => sanitizeText($metadata['author'] ?? ''),
		'description' => sanitizeDescription(is_string($metadata['description'] ?? null) ? $metadata['description'] : ''),
		'version' => sanitizeText(is_int($version) || is_float($version) ? (string)$version : $version),
		'entrypoint' => sanitizeText($metadata['entrypoint'] ?? ''),
		'type' => sanitizeText($metadata['type'] ?? ''),
		'compatibility' => sanitizeText($metadata['compatibility'] ?? ''),
		'url' => sanitizeText($url),
		'method' => TYPE_GIT,
		'directory' => sanitizeText($directory),
	];
	if ($entry['compatibility'] === '') {
		unset($entry['compatibility']);
	}
	return $entry;
}

function isValidVersion(string $version): bool {
	return strlen($version) <= MAX_VERSION_LENGTH && preg_match(VERSION_PATTERN, $version) === 1;
}

/**
 * @param array<string,string|int> $entry
 * @return string|null Why the version or the compatibility of an entry cannot be compared by FreshRSS, or null if they can
 */
function versionError(array $entry): ?string {
	// The version is required, the compatibility is optional
	foreach (['version' => $entry['version'] ?? '', 'compatibility' => $entry['compatibility'] ?? null] as $key => $version) {
		if ($version !== null && !isValidVersion((string)$version)) {
			return "invalid {$key} \"" . printable((string)$version) . '"';
		}
	}
	return null;
}

/**
 * Add the extension of a directory to the list, if it has a valid `metadata.json`
 * @param array<array<string,string|int>> $extensions
 * @param array<int,string> $extensionDirectories
 * @return string|null Why the extension is not added, or null if it is added
 */
function addExtension(array &$extensions, array &$extensionDirectories, string $path, string $url, string $directory): ?string {
	$metadata = readMetadata($path);
	if ($metadata === null) {
		return 'no valid metadata.json';
	}
	$entry = extensionEntry($metadata, $url, $directory);
	$error = versionError($entry);
	if ($error !== null) {
		return $error;
	}
	$extensionDirectories[count($extensions)] = realpath($path) ?: '';
	$extensions[] = $entry;
	return null;
}

/**
 * @return list<array<mixed>> The entries of the current extensions.json
 */
function readExtensionList(): array {
	try {
		$list = json_decode(file_get_contents('extensions.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
	} catch (JsonException $exception) {
		echo 'The previous extensions.json file is not a valid JSON file.', PHP_EOL;
		return [];
	}
	return is_array($list) && is_array($list['extensions'] ?? null) ? array_values(array_filter($list['extensions'], 'is_array')) : [];
}

/**
 * @param array<array<mixed>> $extensions
 * @throws JsonException
 */
function writeExtensionList(array $extensions): void {
	$sortKey = static fn(array $extension): array => [$extension['name'] ?? '', $extension['url'] ?? '', $extension['directory'] ?? ''];
	usort($extensions, static fn(array $a, array $b): int => $sortKey($a) <=> $sortKey($b));
	$output = [
		'version' => VERSION,
		'extensions' => $extensions,
	];
	file_put_contents('extensions.json', json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
}

// The functions above can be tested without running the script
if (get_included_files()[0] !== __FILE__) {
	return;
}
chdir(__DIR__);
$tempFolder = './third-party/';
$extensions = [];
/** @var array<int,string> $extensionDirectories Absolute path of the directory of each extension, with the same keys as $extensions */
$extensionDirectories = [];
/** @var array<string,array{url:string,directories:list<string>}> $gitRepositories */
$gitRepositories = [];

// ------------------------------------------------------------------- //
// Read the official extensions, from the directories of this repository //
// ------------------------------------------------------------------- //
/** @var list<string> $skippedExtensions */
$skippedExtensions = [];
foreach (glob('xExtension-*', GLOB_ONLYDIR) ?: [] as $directory) {
	$error = addExtension($extensions, $extensionDirectories, $directory, OFFICIAL_URL, $directory);
	if ($error !== null) {
		$skippedExtensions[] = OFFICIAL_URL . " ({$directory}): {$error}";
	}
}

// With `--official`, only the official extensions are updated in extensions.json, e.g. in a pull request, without fetching anything.
// With `--check`, the script fails if `--official` would change extensions.json.
$options = getopt('', ['check', 'official']);
if (isset($options['check']) || isset($options['official'])) {
	if ($skippedExtensions !== []) {
		echo 'Invalid official extensions:', PHP_EOL, '* ', implode(PHP_EOL . '* ', $skippedExtensions), PHP_EOL;
		exit(1);
	}
	$thirdPartyExtensions = [];
	$previousOfficialExtensions = [];
	foreach (readExtensionList() as $extension) {
		if (($extension['url'] ?? null) !== OFFICIAL_URL) {
			$thirdPartyExtensions[] = $extension;
		} elseif (is_string($extension['directory'] ?? null)) {
			$previousOfficialExtensions[$extension['directory']] = $extension;
		}
	}
	$officialExtensions = [];
	foreach ($extensions as $extension) {
		$directory = (string)$extension['directory'];
		// The number of PHPStan errors is only counted by the complete generation
		$phpstanErrors = $previousOfficialExtensions[$directory]['phpstan_errors'] ?? null;
		if (is_int($phpstanErrors)) {
			$extension['phpstan_errors'] = $phpstanErrors;
		}
		$officialExtensions[$directory] = $extension;
	}
	$changes = [];
	foreach (array_keys($officialExtensions + $previousOfficialExtensions) as $directory) {
		if (($officialExtensions[$directory] ?? null) !== ($previousOfficialExtensions[$directory] ?? null)) {
			$changes[] = $directory;
		}
	}
	if (isset($options['check'])) {
		if ($changes !== []) {
			echo 'extensions.json does not match the metadata.json of the official extensions: ', implode(', ', $changes), PHP_EOL;
			echo 'Run `./generate.php --official` to update it.', PHP_EOL;
			exit(1);
		}
		echo 'extensions.json matches the metadata.json of the official extensions.', PHP_EOL;
		exit(0);
	}
	try {
		writeExtensionList([...$thirdPartyExtensions, ...array_values($officialExtensions)]);
	} catch (JsonException $exception) {
		echo 'The extensions.json file can not be generated.', PHP_EOL;
		exit(1);
	}
	echo 'Official extensions updated in extensions.json: ', $changes === [] ? 'none' : implode(', ', $changes), PHP_EOL;
	exit(0);
}

if (file_exists($tempFolder)) {
	// TODO: Improve by keeping git copy if possible (e.g. fetch + reset)
	exec("rm -rf -- {$tempFolder}");
}

// ------------------------------------------------------------------------------- //
// Parse the repositories.json file to extract the third-party extension locations //
// ------------------------------------------------------------------------------- //
try {
	$repositories = json_decode(file_get_contents('repositories.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
	if (!is_array($repositories)) {
		throw new RuntimeException('Not an array!');
	}
} catch (Exception $exception) {
	echo 'The repositories.json file is not a valid JSON file.', PHP_EOL;
	exit(1);
}

foreach ($repositories as $repository) {
	$gitRepository = readRepository($repository);
	if (is_string($gitRepository)) {
		echo 'Invalid entry in repositories.json: ', $gitRepository, PHP_EOL;
	} else {
		$gitRepositories[sha1($gitRepository['url'])] = $gitRepository;
	}
}

// ----------------------------------------------------------- //
// Clone the git repositories in parallel, to extract metadata //
// ----------------------------------------------------------- //
echo 'Fetching ', count($gitRepositories), ' repositories', PHP_EOL;
['errors' => $fetchErrors, 'retried' => $retried] = fetchRepositories($gitRepositories, $tempFolder);
foreach ($gitRepositories as $key => $gitRepository) {
	if (isset($fetchErrors[$key])) {
		continue;
	}
	foreach ($gitRepository['directories'] as $directory) {
		$error = addExtension($extensions, $extensionDirectories, "{$tempFolder}/{$key}/{$directory}", $gitRepository['url'], $directory);
		if ($error !== null) {
			$skippedExtensions[] = "{$gitRepository['url']} ({$directory}): {$error}";
		}
	}
}

// The extensions of a repository that could not be fetched (e.g. during an outage) are kept from the previous list
$keptExtensions = 0;
foreach ($fetchErrors === [] ? [] : readExtensionList() as $previousExtension) {
	if (is_string($url = $previousExtension['url'] ?? null) && isset($fetchErrors[sha1($url)]) &&
		is_string($directory = $previousExtension['directory'] ?? null) && in_array($directory, $gitRepositories[sha1($url)]['directories'], true)) {
		// Sanitized again, in case the sanitization has changed since: decoded first, so that it is not encoded twice
		$previousMetadata = array_map(static fn(mixed $value): mixed => is_string($value) ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value,
			$previousExtension);
		$previousMetadata['description'] = $previousExtension['description'] ?? '';
		$entry = extensionEntry($previousMetadata, $url, $directory);
		if (is_int($previousExtension['phpstan_errors'] ?? null)) {
			$entry['phpstan_errors'] = $previousExtension['phpstan_errors'];
		}
		$error = versionError($entry);
		if ($error !== null) {
			$skippedExtensions[] = "{$url} ({$directory}): {$error}";
			continue;
		}
		$extensions[] = $entry;
		$keptExtensions++;
	}
}

// ------------------------------------------------------------------------------- //
// Count the PHPStan errors of each extension, when PHPStan and FreshRSS are found //
// ------------------------------------------------------------------------------- //
if (is_file('vendor/bin/phpstan') && is_dir('../FreshRSS/')) {
	echo PHP_EOL, 'Running PHPStan on the extensions', PHP_EOL;
	try {
		$phpstan = new Process([PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', 'phpstan-third-party.neon',
			'--error-format=json', '--no-progress', '--memory-limit=1G', '.'], PHPSTAN_TIMEOUT);
		$phpstanExitCode = $phpstan->wait();
		// PHPStan exits with 1 when errors are found, and with another non-zero code when it cannot analyse
		if ($phpstanExitCode < 0 || $phpstanExitCode > 1) {
			throw new RuntimeException($phpstan->timedOut ? 'timeout after ' . PHPSTAN_TIMEOUT . ' s' : 'PHPStan failed with exit code ' . $phpstanExitCode);
		}
		$phpstanResult = json_decode($phpstan->output, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($phpstanResult) || !is_array($phpstanResult['files'] ?? null) || !is_array($phpstanResult['errors'] ?? null)) {
			throw new RuntimeException('Not a PHPStan JSON output!');
		}

		$phpstanErrors = array_fill_keys(array_keys($extensionDirectories), 0);	// Not the extensions kept from the previous list
		// Attribute each error to the extension with the most specific directory found in the path of the file
		$findExtension = static function (string $path) use ($extensionDirectories): ?int {
			$found = null;
			foreach ($extensionDirectories as $key => $directory) {
				if ($directory !== '' && str_contains($path, $directory . '/') &&
					($found === null || strlen($directory) > strlen($extensionDirectories[$found]))) {
					$found = $key;
				}
			}
			return $found;
		};
		foreach ($phpstanResult['files'] as $file => $fileResult) {
			$key = $findExtension((string)$file);
			if ($key !== null && is_array($fileResult) && is_int($fileResult['errors'] ?? null)) {
				$phpstanErrors[$key] += $fileResult['errors'];
			}
		}
		// Errors not tied to a file, such as internal errors, mention the path of the file being analysed
		foreach ($phpstanResult['errors'] as $error) {
			if (!is_string($error)) {
				continue;
			}
			echo 'PHPStan: ', printable($error), PHP_EOL;
			$key = $findExtension($error);
			if ($key !== null) {
				$phpstanErrors[$key]++;
			}
		}

		foreach ($phpstanErrors as $key => $count) {
			$extensions[$key]['phpstan_errors'] = $count;
		}
	} catch (Exception $exception) {
		echo 'The PHPStan errors can not be counted: ', $exception->getMessage(), PHP_EOL;
	}
}

// --------------- //
// Generate output //
// --------------- //
try {
	writeExtensionList($extensions);

	echo PHP_EOL, 'Summary:', PHP_EOL;
	echo '* Repositories: ', count($gitRepositories) - count($fetchErrors), ' fetched (', $retried, ' after a retry), ', count($fetchErrors), ' failed', PHP_EOL;
	echo '* Extensions: ', \count($extensions), ' listed (', $keptExtensions, ' kept from the previous list), ', count($skippedExtensions), ' skipped', PHP_EOL;
	foreach ($fetchErrors as $key => $error) {
		echo '* Failed: ', $gitRepositories[$key]['url'], ': ', $error, PHP_EOL;
	}
	foreach ($skippedExtensions as $error) {
		echo '* Skipped: ', $error, PHP_EOL;
		if (getenv('GITHUB_ACTIONS') === 'true') {
			echo '::warning::Skipped extension: ', $error, PHP_EOL;
		}
	}
} catch (JsonException $exception) {
	echo 'The extensions.json file can not be generated.', PHP_EOL;
	exit(1);
}
