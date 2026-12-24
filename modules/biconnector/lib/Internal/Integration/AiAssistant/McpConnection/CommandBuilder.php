<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\McpConnection;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\McpConnection\Dto\GatewayResult;
use Bitrix\Main\Localization\Loc;

/**
 * Builds the client command the user copies to register the BI connection.
 *
 * Only the command shell, the connection name and the transport map are fixed here: the address,
 * the authorization scheme and the secret are taken from the contour answer as they came and are
 * quoted for the shell that will run the command, so that the shell reads them as data.
 */
final class CommandBuilder
{
	private const CONNECTION_NAME = 'bitrix24-bi';

	public const CLIENT_CLAUDE = 'claude';
	public const CLIENT_CODEX = 'codex';
	public const CLIENT_UNIVERSAL = 'universal';

	/**
	 * The contour names its transport in its own words, while the client flag accepts stdio, sse or
	 * http, where streamable HTTP is http. An unknown transport is passed through untouched: a
	 * visibly wrong command is better than a plausible one that connects nowhere.
	 */
	private const TRANSPORT_FLAGS = [
		'streamable-http' => 'http',
	];

	/**
	 * @param GatewayResult $issued Answer of the issue or reissue call, the source of the server block.
	 * @param string $token The secret returned by that same call.
	 * @return string|null Null when the answer carries no address; the caller turns that into
	 * the BI_MCP_SERVER_URL_MISSING refusal.
	 */
	public static function build(GatewayResult $issued, string $token): ?string
	{
		$url = $issued->getServerUrl();
		if ($url === null || trim($url) === '')
		{
			return null;
		}

		$transport = (string)$issued->getServerTransport();
		$authorization = (string)$issued->getServerAuthorization();

		return 'claude mcp add --transport ' . self::quote(self::TRANSPORT_FLAGS[$transport] ?? $transport)
			. ' ' . self::CONNECTION_NAME
			. ' ' . self::quote($url)
			. ' --header ' . self::quote('Authorization: ' . $authorization . ' ' . $token)
		;
	}

	/**
	 * The same connection for every client the popup offers: the Claude Code command, the Codex
	 * config.toml block and the plain address with the header for any other agent. The Codex command
	 * line has no flag for a header with a fixed secret, so its answer is the table of the config file
	 * (the secret there is a TOML string, escaped for it).
	 *
	 * @return array<string, string>|null Null when {@see self::build()} builds nothing.
	 */
	public static function buildAll(GatewayResult $issued, string $token): ?array
	{
		$claude = self::build($issued, $token);
		if ($claude === null)
		{
			return null;
		}

		$url = (string)$issued->getServerUrl();
		$header = 'Authorization: ' . (string)$issued->getServerAuthorization() . ' ' . $token;
		[$headerName, $headerValue] = explode(': ', $header, 2);

		return [
			self::CLIENT_CLAUDE => $claude,
			self::CLIENT_CODEX => '[mcp_servers.' . self::CONNECTION_NAME . "]\n"
				. 'url = ' . self::tomlString($url) . "\n"
				. 'http_headers = { '
				. self::tomlString($headerName) . ' = ' . self::tomlString($headerValue) . ' }',
			self::CLIENT_UNIVERSAL => Loc::getMessage('BIC_MCP_CONNECTION_UNIVERSAL_SETTINGS', [
				'#URL#' => $url,
				'#TRANSPORT#' => 'streamable HTTP',
				'#HEADER#' => $header,
			]),
		];
	}

	/**
	 * A TOML basic string: JSON escaping is a subset of it that covers quotes, backslashes and
	 * control characters.
	 */
	private static function tomlString(string $value): string
	{
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

		return (string)json_encode($value, $flags);
	}

	/**
	 * Wraps a value in POSIX single quotes, the only quoting form where the shell expands nothing.
	 * An inner single quote is closed, escaped and reopened, so the value reaches the client intact.
	 */
	private static function quote(string $value): string
	{
		return "'" . str_replace("'", "'\\''", $value) . "'";
	}
}
