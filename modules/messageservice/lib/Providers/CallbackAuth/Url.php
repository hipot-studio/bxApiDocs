<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Config\Option as MainOption;
use Bitrix\Main\Context;
use Bitrix\MessageService\Providers\Base\Option;

/**
 * The only place that knows the shape of a callback URL: every registration path builds it here,
 * so a URL without the sender token cannot be produced.
 */
final class Url
{
	/**
	 * @throws HostNotConfiguredException
	 */
	public static function build(string $senderId, Option $optionManager): string
	{
		$hostUrl = self::getHostUrl();
		$token = (new TokenManager($senderId, $optionManager))->ensure();

		return $hostUrl
			. '/bitrix/tools/messageservice/callback_' . $senderId . '.php'
			. '?token=' . urlencode($token)
		;
	}

	/**
	 * The host comes only from the portal settings: the Host header of the current request is controlled by
	 * the client, and the URL carries the sender token to whatever host it names.
	 */
	private static function getHostUrl(): string
	{
		$host = (defined('SITE_SERVER_NAME') && SITE_SERVER_NAME)
			? (string)SITE_SERVER_NAME
			: (string)MainOption::get('main', 'server_name', '')
		;
		$host = trim($host);
		if ($host === '')
		{
			throw new HostNotConfiguredException();
		}

		$protocol = self::isPlainHttpRequest() ? 'http' : 'https';
		$port = (int)Context::getCurrent()->getServer()->getServerPort();
		if ($port !== 80 && $port !== 443 && $port > 0 && !str_contains($host, ':'))
		{
			$host .= ':' . $port;
		}
		elseif ($protocol === 'http' && $port === 80)
		{
			$host = str_replace(':80', '', $host);
		}
		elseif ($protocol === 'https' && $port === 443)
		{
			$host = str_replace(':443', '', $host);
		}

		return $protocol . '://' . rtrim($host, '/');
	}

	/**
	 * Agents and the queue may run from cron, where no request tells the scheme of the portal: the token
	 * then goes over HTTPS rather than in clear text, and plain HTTP stays only for a plain HTTP hit.
	 */
	private static function isPlainHttpRequest(): bool
	{
		$context = Context::getCurrent();
		if ((string)$context->getServer()->getRequestMethod() === '')
		{
			return false;
		}

		return !$context->getRequest()->isHttps();
	}
}
