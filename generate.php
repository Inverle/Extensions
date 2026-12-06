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
$tempFolder = './third-party/';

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

	private function read(): void {
		$this->output .= stream_get_contents($this->pipes[1]) ?: '';
		$this->error = substr($this->error . (stream_get_contents($this->pipes[2]) ?: ''), -4096);
	}
}

/** Last line of a text from an untrusted source, without control characters (e.g. terminal escape sequences) */
function printable(string $text): string {
	$lines = preg_split('/[\r\n]+/', trim($text)) ?: [];
	return trim(preg_replace('/\p{Cc}+/u', ' ', mb_scrub(end($lines) ?: '', 'UTF-8')) ?? '');
}

/**
 * Clone the repositories in parallel, each with a timeout and retries
 * @param array<string,string> $urls URL of each repository, by name of its directory in $folder
 * @return array{errors:array<string,string>,retried:int} Error of each repository that could not be cloned, and number of repositories cloned after a retry
 */
function cloneRepositories(array $urls, string $folder): array {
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
				$running[$key] = new Process(['git', 'clone', '--quiet', '--single-branch', '--depth=1', '--no-tags', '--', $urls[$key], "{$folder}/{$key}"],
					FETCH_TIMEOUT, ['GIT_TERMINAL_PROMPT' => '0'] + getenv());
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
				echo 'Fetched ', $urls[$key], $attempts[$key] > 1 ? " (attempt {$attempts[$key]})" : '', PHP_EOL;
				$retried += $attempts[$key] > 1 ? 1 : 0;
				continue;
			}
			$error = $process->timedOut ? 'timeout after ' . FETCH_TIMEOUT . ' s' : printable($process->error);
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

$extensions = [];
/** @var array<int,string> $extensionDirectories Absolute path of the directory of each extension, with the same keys as $extensions */
$extensionDirectories = [];
/** @var array<string,array{url:string,directories:list<string>}> $gitRepositories */
$gitRepositories = [];
if (file_exists($tempFolder)) {
	// TODO: Improve by keeping git copy if possible (e.g. fetch + reset)
	exec("rm -rf -- {$tempFolder}");
}

/**
 * Add the extension of a directory to the list, if it has a valid `metadata.json`
 * @param array<array<mixed>> $extensions
 * @param array<int,string> $extensionDirectories
 */
function addExtension(array &$extensions, array &$extensionDirectories, string $path, string $url, string $directory): bool {
	try {
		$metadata = json_decode(file_get_contents($path . '/metadata.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($metadata)) {
			throw new ParseError('Not an array!');
		}
	} catch (Exception $exception) {
		return false;
	}
	$metadata['url'] = $url;
	$metadata['version'] = is_scalar($metadata['version'] ?? null) ? strval($metadata['version']) : '';
	$metadata['method'] = TYPE_GIT;
	$metadata['directory'] = $directory;

	$allowed_keys = [
		'name',
		'author',
		'description',
		'version',
		'entrypoint',
		'type',
		'url',
		'method',
		'directory',
		'compatibility',
	];

	// Sanitize extension values to prevent HTML injection (when rendered by FreshRSS)
	// Also clean unnecessary keys
	foreach ($metadata as $k => $v) {
		if ($k === 'description') {
			continue;
		}
		if (!in_array($k, $allowed_keys, true)) {
			unset($metadata[$k]);
			continue;
		}
		$metadata[$k] = htmlspecialchars(is_string($metadata[$k]) ? $metadata[$k] : '', ENT_COMPAT, 'UTF-8');
	}
	$metadata['description'] = strip_tags(is_string($metadata['description'] ?? null) ? $metadata['description'] : '', allowed_tags: ['a']);

	$extensionDirectories[count($extensions)] = realpath($path) ?: '';
	$extensions[] = $metadata;
	return true;
}

// ------------------------------------------------------------------- //
// Read the official extensions, from the directories of this repository //
// ------------------------------------------------------------------- //
foreach (glob('xExtension-*', GLOB_ONLYDIR) ?: [] as $directory) {
	addExtension($extensions, $extensionDirectories, $directory, OFFICIAL_URL, $directory);
}

// ------------------------------------------------------------------------------- //
// Parse the repositories.json file to extract the third-party extension locations //
// ------------------------------------------------------------------------------- //
try {
	$repositories = json_decode(file_get_contents('repositories.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
	if (!is_array($repositories)) {
		throw new ParseError('Not an array!');
	}
} catch (Exception $exception) {
	echo 'The repositories.json file is not a valid JSON file.', PHP_EOL;
	exit(1);
}

foreach ($repositories as $repository) {
	if (!is_array($repository) || !is_string($url = ($repository['url'] ?? null))) {
		continue;
	}
	// Only the listed directories are read (`.` for an extension at the root of its repository),
	// so that a new extension added to a repository is not listed without a review
	$directories = $repository['directories'] ?? null;
	if (!is_array($directories) || !array_is_list($directories) || $directories === []) {
		echo 'Missing or empty directories for ', $url, PHP_EOL;
		continue;
	}
	foreach ($directories as $directory) {
		// A relative path to a directory in the repository, without any hidden directory (e.g. `.git`) nor `..`
		if (!is_string($directory) || ($directory !== '.' && !preg_match('%^[a-zA-Z0-9_-][a-zA-Z0-9._-]*(/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)*$%', $directory))) {
			echo 'Invalid directory for ', $url, PHP_EOL;
			continue 2;
		}
	}
	if (TYPE_GIT === ($repository['type'] ?? null)) {
		$gitRepositories[sha1($url)] = ['url' => $url, 'directories' => $directories];
	}
}

// ----------------------------------------------------------- //
// Clone the git repositories in parallel, to extract metadata //
// ----------------------------------------------------------- //
echo 'Fetching ', count($gitRepositories), ' repositories', PHP_EOL;
$urls = array_map(static fn(array $repository): string => $repository['url'], $gitRepositories);
['errors' => $fetchErrors, 'retried' => $retried] = cloneRepositories($urls, $tempFolder);
$metadataErrors = [];
foreach ($gitRepositories as $key => $gitRepository) {
	if (isset($fetchErrors[$key])) {
		continue;
	}
	foreach ($gitRepository['directories'] as $directory) {
		if (!addExtension($extensions, $extensionDirectories, "{$tempFolder}/{$key}/{$directory}", $gitRepository['url'], $directory)) {
			$metadataErrors[] = "{$gitRepository['url']} ({$directory}): no valid metadata.json";
		}
	}
}

// The extensions of a repository that could not be fetched (e.g. during an outage) are kept from the previous list
$previousExtensions = [];
if ($fetchErrors !== []) {
	try {
		$previousList = json_decode(file_get_contents('extensions.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
		$previousExtensions = is_array($previousList) && is_array($previousList['extensions'] ?? null) ? $previousList['extensions'] : [];
	} catch (Exception $exception) {
		echo 'The previous extensions.json file is not a valid JSON file.', PHP_EOL;
	}
}
$keptExtensions = 0;
foreach ($previousExtensions as $previousExtension) {
	if (is_array($previousExtension) && is_string($url = $previousExtension['url'] ?? null) && isset($fetchErrors[sha1($url)]) &&
		in_array($previousExtension['directory'] ?? null, $gitRepositories[sha1($url)]['directories'], true)) {
		$extensions[] = $previousExtension;
		$keptExtensions++;
	}
}

// ------------------------------------------------------------------------------- //
// Count the PHPStan errors of each extension, when PHPStan and FreshRSS are found //
// ------------------------------------------------------------------------------- //
if (is_file('vendor/bin/phpstan') && is_dir('../FreshRSS/')) {
	echo PHP_EOL, 'Running PHPStan on the extensions', PHP_EOL;
	$phpstanOutput = [];
	$phpstanExitCode = 0;
	$phpstanCommand = escapeshellarg(PHP_BINARY) . ' vendor/bin/phpstan analyse -c phpstan-third-party.neon --error-format=json --no-progress .';
	exec($phpstanCommand, $phpstanOutput, $phpstanExitCode);
	try {
		// PHPStan exits with 1 when errors are found, and with another non-zero code when it cannot analyse
		if ($phpstanExitCode > 1) {
			throw new RuntimeException('PHPStan failed with exit code ' . $phpstanExitCode);
		}
		$phpstanResult = json_decode(implode("\n", $phpstanOutput), true, 512, JSON_THROW_ON_ERROR);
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
			echo 'PHPStan: ', $error, PHP_EOL;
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
usort($extensions, function ($a, $b) {
	return $a['name'] <=> $b['name'];
});
$output = [
	'version' => VERSION,
	'extensions' => $extensions,
];
try {
	file_put_contents('extensions.json', json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);

	echo PHP_EOL, 'Summary:', PHP_EOL;
	echo '* Repositories: ', count($gitRepositories) - count($fetchErrors), ' fetched (', $retried, ' after a retry), ', count($fetchErrors), ' failed', PHP_EOL;
	echo '* Extensions: ', \count($extensions), ' listed (', $keptExtensions, ' kept from the previous list), ', count($metadataErrors), ' not found', PHP_EOL;
	foreach ($fetchErrors as $key => $error) {
		echo '* Failed: ', $gitRepositories[$key]['url'], ': ', $error, PHP_EOL;
	}
	foreach ($metadataErrors as $error) {
		echo '* Not found: ', $error, PHP_EOL;
	}
} catch (Exception $exception) {
	echo 'The extensions.json file can not be generated.', PHP_EOL;
	exit(1);
}
