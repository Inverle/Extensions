#!/usr/bin/env php
<?php

// ------------------- //
// Prepare environment //
// ------------------- //
const VERSION = 0.1;
const TYPE_GIT = 'git';
/** The official extensions are read from the `xExtension-*` directories of this repository */
const OFFICIAL_URL = 'https://github.com/FreshRSS/Extensions';
$tempFolder = './third-party/';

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

// ---------------------------------------- //
// Clone git repository to extract metadata //
// ---------------------------------------- //
foreach ($gitRepositories as $key => $gitRepository) {
	echo 'Processing ', $gitRepository['url'], ' repository', PHP_EOL;
	exec("GIT_TERMINAL_PROMPT=0 git clone --quiet --single-branch --depth 1 --no-tags {$gitRepository['url']} {$tempFolder}/{$key}");

	foreach ($gitRepository['directories'] as $directory) {
		if (!addExtension($extensions, $extensionDirectories, "{$tempFolder}/{$key}/{$directory}", $gitRepository['url'], $directory)) {
			echo 'No valid metadata.json in ', $directory, ' of ', $gitRepository['url'], PHP_EOL;
		}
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

		$phpstanErrors = array_fill(0, \count($extensions), 0);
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

	echo PHP_EOL;
	echo \count($extensions), ' extensions found.', PHP_EOL;
} catch (Exception $exception) {
	echo 'The extensions.json file can not be generated.', PHP_EOL;
	exit(1);
}
