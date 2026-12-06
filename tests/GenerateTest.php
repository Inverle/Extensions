<?php

declare(strict_types=1);

require_once __DIR__ . '/../generate.php';

final class GenerateTest {
	private int $assertions = 0;
	private string $folder = '';

	public function run(): void {
		set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
			throw new ErrorException($message, 0, $severity, $file, $line);
		});
		$this->folder = sys_get_temp_dir() . '/generate-test-' . bin2hex(random_bytes(4));
		mkdir($this->folder);

		try {
			$this->testRepositoryUrls();
			$this->testDirectories();
			$this->testRepositories();
			$this->testPrintable();
			$this->testSanitizeText();
			$this->testSanitizeDescription();
			$this->testExtensionEntry();
			$this->testVersions();
			$this->testMetadata();
			$this->testCheckout();
			$this->testProcessTimeout();
		} finally {
			restore_error_handler();
			exec('rm -rf -- ' . escapeshellarg($this->folder));
		}

		fwrite(STDOUT, "generate.php regression tests passed ({$this->assertions} assertions).\n");
	}

	private function testRepositoryUrls(): void {
		foreach (['https://github.com/FreshRSS/Extensions', 'https://codeberg.org/user/xExtension-Example.git', 'https://git.example.net:8443/a/b'] as $url) {
			$this->assertSame(true, isRepositoryUrl($url), "Valid URL: {$url}");
		}
		$invalid = [
			'http://github.com/FreshRSS/Extensions',
			'file:///etc',
			'ext::sh -c touch% /tmp/pwned',
			'--upload-pack=touch /tmp/pwned',
			'https://user:password@github.com/a/b',
			'https://github.com/a/b?c=d',
			'https://github.com/a/b; touch /tmp/pwned',
			"https://github.com/a/b\n",
		];
		foreach ($invalid as $url) {
			$this->assertSame(false, isRepositoryUrl($url), "Invalid URL: {$url}");
		}
	}

	private function testDirectories(): void {
		foreach (['.', 'xExtension-Example', 'extensions/xExtension-Example', 'Example_2.0'] as $directory) {
			$this->assertSame(true, isValidDirectory($directory), "Valid directory: {$directory}");
		}
		foreach (['', '..', '../x', 'a/../b', 'a/./b', '/etc', '.git', 'a/.git', '-x', 'a b', 'a/', 'a//b', 'x*', ':(top)x', "a\n"] as $directory) {
			$this->assertSame(false, isValidDirectory($directory), "Invalid directory: {$directory}");
		}
	}

	private function testRepositories(): void {
		$url = 'https://github.com/a/b';
		$this->assertSame(['url' => $url, 'directories' => ['.']], readRepository(['url' => $url, 'type' => 'git', 'directories' => ['.']]),
			'An extension at the root of a repository must be listed as `.`');
		$this->assertSame(['url' => $url, 'directories' => ['x', 'y/z']], readRepository(['url' => $url, 'type' => 'git', 'directories' => ['x', 'y/z']]),
			'Listed directories must be kept');
		$invalid = [
			'no URL' => ['type' => 'git', 'directories' => ['.']],
			'not an object' => $url,
			'invalid URL' => ['url' => 'file:///etc', 'type' => 'git', 'directories' => ['.']],
			'no type' => ['url' => $url, 'directories' => ['.']],
			'no directories' => ['url' => $url, 'type' => 'git'],
			'empty directories' => ['url' => $url, 'type' => 'git', 'directories' => []],
			'directories not a list' => ['url' => $url, 'type' => 'git', 'directories' => ['a' => 'x']],
			'directories not an array' => ['url' => $url, 'type' => 'git', 'directories' => '.'],
			'invalid directory' => ['url' => $url, 'type' => 'git', 'directories' => ['x', '../y']],
			'directory not a string' => ['url' => $url, 'type' => 'git', 'directories' => [1]],
		];
		foreach ($invalid as $name => $repository) {
			$this->assertSame(true, is_string(readRepository($repository)), "Invalid repository entry: {$name}");
		}

		$repositories = json_decode(file_get_contents(__DIR__ . '/../repositories.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame(true, is_array($repositories) && $repositories !== [], 'repositories.json must be a non-empty array');
		foreach (is_array($repositories) ? $repositories : [] as $repository) {
			$entry = readRepository($repository);
			$this->assertSame(true, is_array($entry), 'Valid entry in repositories.json: ' . (is_string($entry) ? $entry : ''));
		}
	}

	private function testPrintable(): void {
		$this->assertSame('fatal: a ::error::b [2J c', printable("fatal: a\n::error::b\e[2J\x07c\n"), 'Control characters must be removed');
		$this->assertSame(500, mb_strlen(printable(str_repeat('a', 10_000))), 'Long texts must be shortened');
	}

	private function testSanitizeText(): void {
		$this->assertSame('&lt;b&gt;Tom &amp; &quot;Jerry&#039;s&quot;&lt;/b&gt;', sanitizeText('<b>Tom & "Jerry\'s"</b>'), 'Text must be encoded');
		$this->assertSame('a b', sanitizeText("a\n\u{0085}\eb"), 'Control characters must be removed');
		$this->assertSame('', sanitizeText(['<b>']), 'A value that is not a string must be ignored');
	}

	private function testSanitizeDescription(): void {
		$cases = [
			'Plain text' => 'Plain text',
			'Tom & Jerry <3 &amp; &copy; &gl=US' => 'Tom &amp; Jerry &lt;3 &amp; © &amp;gl=US',
			'"Quotes" and \'apostrophes\'' => '&quot;Quotes&quot; and &#039;apostrophes&#039;',
			'Run <a href="https://example.net/a?b=1&amp;c=2">this</a>.' => 'Run <a href="https://example.net/a?b=1&amp;c=2">this</a>.',
			'<a href="https://example.net/" target="_blank" onclick="alert(1)" style="position:fixed" class="x" id="y">all attributes</a>'
				=> '<a href="https://example.net/">all attributes</a>',
			'<A HREF=" HTTP://example.net/ ">upper case</A>' => '<a href="HTTP://example.net/">upper case</a>',
			'<a href="javascript:alert(1)">JavaScript</a>' => 'JavaScript',
			'<a href="jav&#x09;ascript:alert(1)">encoded JavaScript</a>' => 'encoded JavaScript',
			'<a href="data:text/html,x">data</a>' => 'data',
			'<a href="//example.net/">protocol-relative</a>' => 'protocol-relative',
			'<a href="README.md">relative</a>' => 'relative',
			'<a href="https://example.net/" ></a>empty link' => 'empty link',
			'<a href="https://example.net/"><img src="https://example.net/x.png" onerror="alert(1)">image <b>link</b></a>'
				=> '<a href="https://example.net/">image link</a>',
			'<a href="https://example.net/&quot;onmouseover=&quot;alert(1)">quote</a>'
				=> '<a href="https://example.net/&quot;onmouseover=&quot;alert(1)">quote</a>',
			'<b>bold</b> <i>italic</i> <p>paragraph</p> <table><tr><td>cell</td></tr></table>' => 'bold italic paragraph cell',
			'<script>alert(1)</script><style>body{display:none}</style><template>t</template>text' => 'text',
			'<img src=x onerror=alert(1)><iframe src="https://example.net/"></iframe><meta http-equiv="refresh" content="0;url=//example.net">text' => 'text',
			'<!-- comment -->text' => 'text',
			'unclosed <a href="https://example.net/">link <b>bold' => 'unclosed <a href="https://example.net/">link bold</a>',
			'Unicode: café 日本語 😀 ’' => 'Unicode: café 日本語 😀 ’',
			"invalid \xC3\x28 UTF-8" => 'invalid ?( UTF-8',
			'' => '',
		];
		foreach ($cases as $input => $expected) {
			$output = sanitizeDescription($input);
			$this->assertSame($expected, $output, "Description: {$input}");
			$this->assertSame($output, sanitizeDescription($output), "Sanitizing twice must not change the description: {$input}");
		}

		// Parsed differently by different versions of libxml, but the result must be made only of text and links
		$parserDependent = [
			'<![CDATA[<img src=x onerror=alert(1)>]]>text',
			'<svg><a href="javascript:alert(1)">svg</a><a xlink:href="javascript:alert(1)">xlink</a></svg> <math><a href="javascript:alert(1)">math</a></math>',
			'<noscript><a href="https://example.net/" title="</noscript><img src=x onerror=alert(1)>">x</a></noscript>',
			'<xmp><a href="https://example.net/"></xmp><img src=x onerror=alert(1)>',
			'<textarea></textarea><img src=x onerror=alert(1)></textarea>',
			'<a href="https://example.net/"><a href="javascript:alert(1)">nested</a></a>',
			'<form><button formaction="javascript:alert(1)">form</button></form>',
		];
		foreach ($parserDependent as $input) {
			$output = sanitizeDescription($input);
			$this->assertSame('', preg_replace('%<a href="https?://[^"<>]+">[^"<>]*</a>|[^<>"]%iu', '', $output), "Only text and links: {$input}");
			$this->assertSame($output, sanitizeDescription($output), "Sanitizing twice must not change the description: {$input}");
		}
	}

	private function testExtensionEntry(): void {
		$entry = extensionEntry([
			'version' => 1.5,
			'name' => '<b>Name</b>',
			'description' => '<a href="https://example.net/" onclick="x">Description</a>',
			'author' => ['array'],
			'entrypoint' => 'Example',
			'type' => 'user',
			'unknown' => 'dropped',
			'url' => 'https://overridden.example.net/',
		], 'https://github.com/a/b', 'xExtension-Example');
		$this->assertSame([
			'name' => '&lt;b&gt;Name&lt;/b&gt;',
			'author' => '',
			'description' => '<a href="https://example.net/">Description</a>',
			'version' => '1.5',
			'entrypoint' => 'Example',
			'type' => 'user',
			'url' => 'https://github.com/a/b',
			'method' => 'git',
			'directory' => 'xExtension-Example',
		], $entry, 'An entry must have the expected keys, in a stable order');
		$this->assertSame('1.31', extensionEntry(['compatibility' => '1.31'], '', '')['compatibility'] ?? null, 'A compatibility must be kept');
	}

	private function testVersions(): void {
		$valid = ['0', '1.0', '0.1.0', '1.17.1', '1.01', '1.0-dev', '0.0.1-alpha', '2.0.0-beta.2', '1.0-beta-2', '1.0b1', '1.0RC1', '1.0.0-rc.1',
			'1.0-pl1', '1.0a', '1.0p', '1.0_alpha2', str_repeat('1.', 15) . '1'];
		foreach ($valid as $version) {
			$this->assertSame(true, isValidVersion($version), "Valid version: {$version}");
		}
		foreach (['1.0-dev', '1.0alpha', '1.0a', '1.0beta', '1.0b', '1.0RC', '1.0rc', '1.0pl', '1.0p'] as $version) {
			// version_compare() places any suffix it does not understand before `dev`
			$this->assertSame(1, version_compare($version, '1.0-unknown'), "version_compare() must understand the suffix of {$version}");
		}
		$invalid = ['', ' 1.0', '1.0 ', 'v1.0', '1.0.0+build', '1.0 beta', '1..0', '.1', '1.', '1.0-', '1.0-beta-', 'latest', '1.0-final', '1.0-snapshot',
			'1,0', '1.0.0-beta+exp.sha.5114f85', '1.0E+20', '1.0&lt;', '1.0<script>', str_repeat('1.', 16) . '1', "1.0\n", '١.٠'];
		foreach ($invalid as $version) {
			$this->assertSame(false, isValidVersion($version), "Invalid version: {$version}");
		}

		$this->assertSame(null, versionError(['version' => '1.0', 'compatibility' => '1.28.0']), 'Valid versions must not be reported');
		$this->assertSame(null, versionError(['version' => '1.0']), 'A missing compatibility must not be reported');
		$this->assertSame('invalid version "1.0 final"', versionError(['version' => '1.0 final']), 'An invalid version must be reported');
		$this->assertSame('invalid version ""', versionError(['name' => 'Example']), 'A missing version must be reported');
		$this->assertSame('invalid compatibility "FreshRSS 1.28"', versionError(['version' => '1.0', 'compatibility' => 'FreshRSS 1.28']),
			'An invalid compatibility must be reported');

		$extensions = [];
		$directories = [];
		foreach (['good' => '{"name": "Good", "version": 0.2}', 'bad' => '{"name": "Bad", "version": "2024-01-01 build"}'] as $name => $json) {
			mkdir("{$this->folder}/version-{$name}");
			file_put_contents("{$this->folder}/version-{$name}/metadata.json", $json);
		}
		$this->assertSame(null, addExtension($extensions, $directories, "{$this->folder}/version-good", 'https://github.com/a/b', 'good'),
			'An extension with a valid version must be added');
		$this->assertSame('invalid version "2024-01-01 build"',
			addExtension($extensions, $directories, "{$this->folder}/version-bad", 'https://github.com/a/b', 'bad'),
			'An extension with an invalid version must be skipped');
		$this->assertSame('no valid metadata.json', addExtension($extensions, $directories, "{$this->folder}/version-missing", 'https://github.com/a/b', 'missing'),
			'A directory without metadata.json must be skipped');
		$this->assertSame(['Good'], array_column($extensions, 'name'), 'Only the extension with a valid version must be listed');
		$this->assertSame([0], array_keys($directories), 'Only the extension with a valid version must be analysed');
	}

	private function testMetadata(): void {
		$cases = [
			'valid' => '{"name": "Example"}',
			'number' => '1',
			'string' => '"Example"',
			'null' => 'null',
			'invalid' => '{"name": ',
			'nested' => str_repeat('[', 100) . str_repeat(']', 100),
			'big' => '{"name": "' . str_repeat('a', MAX_METADATA_SIZE) . '"}',
		];
		foreach ($cases as $name => $json) {
			mkdir("{$this->folder}/{$name}");
			file_put_contents("{$this->folder}/{$name}/metadata.json", $json);
		}
		$this->assertSame(['name' => 'Example'], readMetadata("{$this->folder}/valid"), 'A valid metadata.json must be read');
		foreach (array_keys($cases) as $name) {
			if ($name !== 'valid') {
				$this->assertSame(null, readMetadata("{$this->folder}/{$name}"), "Invalid metadata.json ({$name}) must be ignored without error");
			}
		}

		mkdir("{$this->folder}/link");
		symlink("{$this->folder}/valid/metadata.json", "{$this->folder}/link/metadata.json");
		symlink("{$this->folder}/valid", "{$this->folder}/directory-link");
		$this->assertSame(null, readMetadata("{$this->folder}/link"), 'A symbolic link must not be read');
		$this->assertSame(null, readMetadata("{$this->folder}/directory-link"), 'A symbolic link to a directory must not be read');
		$this->assertSame(null, readMetadata("{$this->folder}/missing"), 'A missing metadata.json must be ignored');
	}

	private function testCheckout(): void {
		$repository = "{$this->folder}/repository";
		mkdir("{$repository}/xExtension-A", 0777, true);
		mkdir("{$repository}/xExtension-Big");
		file_put_contents("{$repository}/xExtension-A/metadata.json", '{"name": "A"}');
		symlink('/etc/hostname', "{$repository}/xExtension-A/link.php");
		file_put_contents("{$repository}/xExtension-Big/big.bin", str_repeat('0', MAX_CHECKOUT_SIZE + 1));
		$git = 'git -c user.name=Test -c user.email=test@example.net -c commit.gpgsign=false -C ' . escapeshellarg($repository);
		exec("{$git} init --quiet && {$git} add --all && {$git} commit --quiet -m Test && {$git} config core.symlinks false", $output, $exitCode);
		$this->assertSame(0, $exitCode, 'Test repository must be created');
		exec("rm -rf -- " . escapeshellarg("{$repository}/xExtension-A") . ' ' . escapeshellarg("{$repository}/xExtension-Big"));

		checkoutDirectories($repository, ['xExtension-A', 'xExtension-Missing']);
		$this->assertSame(true, is_file("{$repository}/xExtension-A/metadata.json"), 'A listed directory must be checked out');
		$this->assertSame(false, is_link("{$repository}/xExtension-A/link.php"), 'A symbolic link must be checked out as a plain file');
		$this->assertSame(false, file_exists("{$repository}/xExtension-Big"), 'A directory that is not listed must not be checked out');

		try {
			checkoutDirectories($repository, ['.']);
			$this->assertSame(true, false, 'A repository too big must not be checked out');
		} catch (RuntimeException $exception) {
			$this->assertSame(true, str_starts_with($exception->getMessage(), 'Too big'), 'A repository too big must not be checked out');
		}
		$this->assertSame(false, file_exists("{$repository}/xExtension-Big"), 'A repository too big must not be checked out');
	}

	private function testProcessTimeout(): void {
		$start = microtime(true);
		$process = new Process(['sleep', '10'], 1);
		$this->assertSame(-1, $process->wait(), 'A process must be killed after its timeout');
		$this->assertSame(true, $process->timedOut, 'A process killed after its timeout must be reported');
		$this->assertSame(true, microtime(true) - $start < 5, 'A process must be killed soon after its timeout');
	}

	private function assertSame(mixed $expected, mixed $actual, string $message): void {
		$this->assertions++;
		if ($expected !== $actual) {
			throw new RuntimeException($message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
		}
	}
}

(new GenerateTest())->run();
