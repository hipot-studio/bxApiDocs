<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\LegalRegistry;

/** Windows ACL proof for the private export namespace. Every failed proof refuses storage. */
final class ExportWindowsPrivateStorage
{
	private const INPUT_LIMIT = 2048;
	private const OUTPUT_LIMIT = 256;
	private const DEADLINE_SECONDS = 5;
	private const SYSTEM_SID = 'S-1-5-18';
	private const ADMINISTRATORS_SID = 'S-1-5-32-544';

	private static ?string $writerSid = null;
	private static ?string $runtimeProfile = null;

	private const SCRIPT = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
	[Console]::InputEncoding = [Text.UTF8Encoding]::new($false)
	[Console]::OutputEncoding = [Text.UTF8Encoding]::new($false)
	$json = [Console]::In.ReadLine()
	if (!$json -or $json.Length -gt 2048) { throw 'input' }
	$r = ConvertFrom-Json -InputObject $json
	$sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
	if (!$sid -or $sid -notmatch '^S-1-[0-9-]+$') { throw 'identity' }
	$sys = 'S-1-5-18'
	$admins = 'S-1-5-32-544'
	$allowed = @($sid, $sys, $admins)
	$trustedInstaller = [Security.Principal.NTAccount]::new('NT SERVICE', 'TrustedInstaller').Translate(
		[Security.Principal.SecurityIdentifier]).Value
	if ($trustedInstaller -ne 'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464') {
		throw 'trusted-owner'
	}
	$ancestorAllowed = @($sid, $sys, $admins, $trustedInstaller)
	function PathPart([string]$p) {
		if (!$p -or $p.Length -gt 1024 -or $p -notmatch '^[A-Za-z]:\\[^\\:][^:]*$' -or
			$p -match '[\x00-\x1f]' -or $p -match '(^|\\)\.\.?($|\\)' -or
			$p -match '(^|\\)[^\\]*[. ](\\|$)') { throw 'path' }
		$full = [IO.Path]::GetFullPath($p)
		if (![string]::Equals($p, $full, [StringComparison]::OrdinalIgnoreCase)) { throw 'alias' }
		return $full
	}
	function Under([string]$child, [string]$parent) {
		return [string]::Equals($child, $parent, [StringComparison]::OrdinalIgnoreCase) -or
			$child.StartsWith($parent + '\', [StringComparison]::OrdinalIgnoreCase)
	}
	function Rules([Security.AccessControl.FileSystemSecurity]$acl, [bool]$private) {
		if ($private -and !$acl.AreAccessRulesProtected) { throw 'inheritance' }
		$rules = $acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier])
		$writerAccess = $false
		foreach ($rule in $rules) {
			$who = $rule.IdentityReference.Value
			$rights = [int]$rule.FileSystemRights
			if ($private) {
				if ($who -notin $allowed -or $rule.AccessControlType -ne 'Allow') { throw 'acl' }
				if ($who -eq $sid -and ($rights -band 0x1f01ff) -eq 0x1f01ff) { $writerAccess = $true }
			} elseif ($who -notin $ancestorAllowed -and $rule.AccessControlType -eq 'Allow' -and
				($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -eq 0 -and
				($rights -band 0xD0142) -ne 0) { throw 'parent-acl' }
		}
		if ($private -and !$writerAccess) { throw 'writer-acl' }
	}
	function Check([string]$p, [string]$root, [bool]$file) {
		$parts = $p.Split('\')
		$here = $parts[0] + '\'
		$drive = [IO.DirectoryInfo]::new($here)
		if (!$drive.Exists -or (($drive.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0)) {
			throw 'drive'
		}
		$driveAcl = $drive.GetAccessControl()
		if ($driveAcl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $ancestorAllowed) {
			throw 'drive-owner'
		}
		Rules $driveAcl $false
		for ($i = 1; $i -lt $parts.Length; $i++) {
			if (!$parts[$i]) { throw 'part' }
			$here = [IO.Path]::Combine($here, $parts[$i])
			$lastFile = $file -and $i -eq $parts.Length - 1
			$info = if ($lastFile) { [IO.FileInfo]::new($here) } else { [IO.DirectoryInfo]::new($here) }
			$info.Refresh()
			if (!$info.Exists -or (($info.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0)) {
				throw 'reparse-or-missing'
			}
			$acl = $info.GetAccessControl()
			$private = Under $here $root
		$owner = $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
		if (($private -and $owner -ne $sid) -or (!$private -and $owner -notin $ancestorAllowed)) {
			throw 'owner'
		}
			Rules $acl ($private -and !$lastFile)
			if ($private -and $lastFile) {
				$rules = $acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier])
				$writerAccess = $false
				foreach ($rule in $rules) {
					if ($rule.IdentityReference.Value -notin $allowed -or $rule.AccessControlType -ne 'Allow') {
						throw 'file-acl'
					}
					if ($rule.IdentityReference.Value -eq $sid -and
						([int]$rule.FileSystemRights -band 0x1f01ff) -eq 0x1f01ff) { $writerAccess = $true }
				}
				if (!$writerAccess) { throw 'file-writer-acl' }
			}
		}
	}
	if ($r.action -eq 'identity') {
		$probe = PathPart ([string]$r.probe)
		$info = [IO.FileInfo]::new($probe)
		if (!$info.Exists -or (($info.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) -or
			$info.GetAccessControl().GetOwner([Security.Principal.SecurityIdentifier]).Value -ne $sid) {
			throw 'probe'
		}
		[Console]::Out.Write('I:' + $sid)
		exit 0
	}
	if ($r.action -eq 'profile') {
		$profile = PathPart ([System.Environment]::GetFolderPath(
			[System.Environment+SpecialFolder]::LocalApplicationData))
		[Console]::Out.Write('P:' + $sid + "`n" + $profile)
		exit 0
	}
	if ($r.sid -ne $sid) { throw 'sid' }
	$root = PathPart ([string]$r.root)
	$docroot = PathPart ([string]$r.docroot)
	$path = PathPart ([string]$r.path)
	if ((Under $root $docroot) -or (Under $docroot $root) -or !(Under $path $root)) {
		throw 'containment'
	}
	if ($r.action -eq 'create') {
		$parent = [IO.Path]::GetDirectoryName($path)
		if (!$parent -or $parent -eq $path) { throw 'parent' }
		Check $parent $root $false
		$security = [Security.AccessControl.DirectorySecurity]::new()
		$security.SetOwner([Security.Principal.SecurityIdentifier]::new($sid))
		$security.SetAccessRuleProtection($true, $false)
		foreach ($who in $allowed) {
			$rule = [Security.AccessControl.FileSystemAccessRule]::new(
				[Security.Principal.SecurityIdentifier]::new($who),
				[Security.AccessControl.FileSystemRights]::FullControl,
				[Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit',
				[Security.AccessControl.PropagationFlags]::None,
				[Security.AccessControl.AccessControlType]::Allow)
			$security.AddAccessRule($rule)
		}
		[IO.Directory]::CreateDirectory($path, $security) | Out-Null
		Check $path $root $false
	} elseif ($r.action -eq 'directory') {
		Check $path $root $false
	} elseif ($r.action -eq 'file') {
		Check $path $root $true
	} else { throw 'action' }
	[Console]::Out.Write('Y')
} catch { [Console]::Out.Write('N'); exit 1 }
POWERSHELL;

	private function __construct()
	{
	}

	public static function runtimeRoot(): ?string
	{
		$docroot = self::documentRoot();
		if ($docroot === null)
		{
			return null;
		}
		$profile = self::profilePath($docroot);
		if ($profile === null || self::overlap($profile, $docroot))
		{
			return null;
		}
		$sid = self::$writerSid;
		if ($sid === null)
		{
			return null;
		}
		$root = $profile . '/bitrix-crm-legal-registry-export-'
			. substr(hash('sha256', $docroot), 0, 32) . '-' . substr(hash('sha256', $sid), 0, 32);

		return self::ensureDirectory($root, $root, $docroot) ? $root : null;
	}

	private static function profilePath(string $docroot): ?string
	{
		if (self::$runtimeProfile !== null)
		{
			return self::$runtimeProfile;
		}
		$output = self::runPowerShell(['action' => 'profile']);
		if ($output === null || preg_match('/^P:(S-1-(?:[0-9]+-)+[0-9]+)\n([^\r\n]+)$/D', $output,
			$matches) !== 1)
		{
			return null;
		}
		$profile = self::existingPath($matches[2]);
		if ($profile === null || self::overlap($profile, $docroot) || !is_dir($profile)
			|| !is_writable($profile) || self::writerSid($profile, true) !== $matches[1])
		{
			return null;
		}

		return self::$runtimeProfile = $profile;
	}

	public static function configuredRoot(string $configured): ?string
	{
		$root = self::existingPath($configured);
		$docroot = self::documentRoot();
		if ($root === null || $docroot === null || self::overlap($root, $docroot)
			|| self::writerSid($root) === null || !self::verify('directory', $root, $root, $docroot))
		{
			return null;
		}

		return $root;
	}

	public static function createDirectory(string $path, string $root): bool
	{
		return self::ensureDirectory($path, $root, self::documentRoot());
	}

	public static function isDirectory(string $path, string $root): bool
	{
		return self::verify('directory', $path, $root, self::documentRoot());
	}

	public static function isFile(string $path, string $root): bool
	{
		return self::verify('file', $path, $root, self::documentRoot());
	}

	public static function canonicalAlias(string $path, string $root): ?string
	{
		$canonical = self::existingPath($path);
		if ($canonical === null || !self::within($canonical, $root))
		{
			return null;
		}

		return $canonical;
	}

	private static function ensureDirectory(string $path, string $root, ?string $docroot): bool
	{
		return self::verify('create', $path, $root, $docroot);
	}

	private static function verify(string $action, string $path, string $root, ?string $docroot): bool
	{
		if ($docroot === null || self::$writerSid === null || !self::validPath($path)
			|| !self::validPath($root) || !self::within($path, $root) || self::overlap($root, $docroot))
		{
			return false;
		}
		$output = self::runPowerShell(['action' => $action, 'path' => self::native($path),
			'root' => self::native($root), 'docroot' => self::native($docroot), 'sid' => self::$writerSid]);

		return $output === 'Y';
	}

	private static function writerSid(string $temp, bool $requireProbe = false): ?string
	{
		if (self::$writerSid !== null && !$requireProbe)
		{
			return self::$writerSid;
		}
		$probe = @tempnam($temp, 'crm-export-');
		if ($probe === false || self::existingPath(dirname($probe)) !== $temp)
		{
			if ($probe !== false)
			{
				@unlink($probe);
			}
			return null;
		}
		try
		{
			$output = self::runPowerShell(['action' => 'identity', 'probe' => self::native($probe)]);
		}
		finally
		{
			@unlink($probe);
		}
		if ($output === null || preg_match('/^I:(S-1-(?:[0-9]+-)+[0-9]+)$/D', $output, $matches) !== 1)
		{
			return null;
		}
		if (self::$writerSid !== null && self::$writerSid !== $matches[1])
		{
			return null;
		}

		return self::$writerSid = $matches[1];
	}

	private static function runPowerShell(array $request): ?string
	{
		if (DIRECTORY_SEPARATOR !== '\\' || PHP_INT_SIZE < 8 || !function_exists('proc_open'))
		{
			return null;
		}
		$systemRoot = getenv('SystemRoot');
		if (!is_string($systemRoot) || !self::validPath(str_replace('\\', '/', $systemRoot)))
		{
			return null;
		}
		$executable = rtrim($systemRoot, '\\/') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
		if (!is_file($executable))
		{
			return null;
		}
		$encoded = base64_encode(mb_convert_encoding(self::SCRIPT, 'UTF-16LE', 'UTF-8'));
		if (strlen($encoded) > 24000)
		{
			return null;
		}
		try
		{
			$payload = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		}
		catch (\JsonException)
		{
			return null;
		}
		if (strlen($payload) > self::INPUT_LIMIT - 1)
		{
			return null;
		}

		return self::run([$executable, '-NoProfile', '-NonInteractive', '-EncodedCommand', $encoded],
			$payload . "\n");
	}

	/** One small request and reply; Windows anonymous pipes cannot be selected or made nonblocking. */
	private static function run(array $command, string $payload): ?string
	{
		if (!function_exists('proc_open') || strlen($payload) > self::INPUT_LIMIT)
		{
			return null;
		}
		$pipes = [];
		$nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
		$process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'],
			2 => ['file', $nullDevice, 'w']],
			$pipes, null, null, ['bypass_shell' => true]);
		if (!is_resource($process))
		{
			return null;
		}
		$finished = false;
		try
		{
			if (fwrite($pipes[0], $payload) !== strlen($payload))
			{
				return null;
			}
			fclose($pipes[0]);
			unset($pipes[0]);
			$deadline = microtime(true) + self::DEADLINE_SECONDS;
			while (microtime(true) < $deadline)
			{
				$status = proc_get_status($process);
				if (!$status['running'])
				{
					$finished = $status['exitcode'] === 0;
					break;
				}
				usleep(10000);
			}
			if (!$finished)
			{
				return null;
			}
			$output = stream_get_contents($pipes[1], self::OUTPUT_LIMIT + 1);

			return is_string($output) && strlen($output) <= self::OUTPUT_LIMIT ? $output : null;
		}
		finally
		{
			if (!$finished)
			{
				@proc_terminate($process);
				$stopDeadline = microtime(true) + 0.25;
				while (proc_get_status($process)['running'] && microtime(true) < $stopDeadline)
				{
					usleep(10000);
				}
				if (proc_get_status($process)['running'])
				{
					@proc_terminate($process, 9);
				}
			}
			foreach ($pipes as $pipe)
			{
				fclose($pipe);
			}
			@proc_close($process);
		}
	}

	private static function documentRoot(): ?string
	{
		$path = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');

		return $path === '' ? null : self::existingPath($path);
	}

	private static function existingPath(string $path): ?string
	{
		if (!self::validPath($path))
		{
			return null;
		}
		$canonical = realpath($path);
		if ($canonical === false)
		{
			return null;
		}
		$canonical = str_replace('\\', '/', $canonical);
		$given = rtrim(str_replace('\\', '/', $path), '/');
		if (!self::validPath($canonical) || strcasecmp($canonical, $given) !== 0)
		{
			return null;
		}

		return $canonical;
	}

	private static function validPath(string $path): bool
	{
		return strlen($path) <= 1024 && preg_match('~^[A-Za-z]:/[^/:\x00-\x1f][^:\x00-\x1f]*$~D',
			str_replace('\\', '/', $path)) === 1
			&& preg_match('~(?:^|/)(?:\.{1,2}|[^/]*[. ])(?:/|$)~D', str_replace('\\', '/', $path)) !== 1;
	}

	private static function within(string $path, string $root): bool
	{
		return strcasecmp($path, $root) === 0 || strncasecmp($path, $root . '/', strlen($root) + 1) === 0;
	}

	private static function overlap(string $left, string $right): bool
	{
		return self::within($left, $right) || self::within($right, $left);
	}

	private static function native(string $path): string
	{
		return str_replace('/', '\\', $path);
	}
}
