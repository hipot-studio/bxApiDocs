<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Service;

use Bitrix\AiAssistant\Install\RouteRegistrar;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

/** The portal's own MCP endpoint, shared by the connection list and the dev check page. */
final class PortalMcpEndpoint
{
	/** The protocol endpoint of the portal, see the routing of the module. */
	public const PATH = '/mcp/server/';

	/** Build the endpoint from portal settings, never from the request Host header. */
	public static function getUrl(): string
	{
		$host = defined('SITE_SERVER_NAME') && SITE_SERVER_NAME !== ''
			? (string)SITE_SERVER_NAME
			: (string)Option::get('main', 'server_name', '');

		if ($host === '')
		{
			return self::PATH;
		}

		return rtrim(str_contains($host, '://') ? $host : 'https://' . $host, '/') . self::PATH;
	}

	/**
	 * Ready-made administrator phrases about why the endpoint would not work for MCP clients.
	 * An empty array means the host, the scheme and the route are all in order.
	 *
	 * @return string[]
	 */
	public static function getSetupHints(bool $isHttpsRequest, ?string $routesConfigPath = null): array
	{
		$url = self::getUrl();
		$hints = [];

		if (str_starts_with($url, '/'))
		{
			$hints[] = (string)Loc::getMessage('AIASSISTANT_MCP_ENDPOINT_HINT_NO_HOST');
		}
		elseif (!str_starts_with($url, 'https://') || !$isHttpsRequest)
		{
			$hints[] = (string)Loc::getMessage('AIASSISTANT_MCP_ENDPOINT_HINT_NOT_HTTPS');
		}

		if (!RouteRegistrar::isRegistered($routesConfigPath))
		{
			$hints[] = (string)Loc::getMessage('AIASSISTANT_MCP_ENDPOINT_HINT_NO_ROUTE');
		}

		return $hints;
	}
}
