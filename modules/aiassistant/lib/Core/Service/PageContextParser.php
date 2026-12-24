<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\Main\Web\Uri;

final class PageContextParser
{
	/**
	 * Parses and sanitises the pageContext payload coming from the IM message
	 * pipeline before it is forwarded to the Marta backend.
	 */
	public function parse(mixed $context): ?array
	{
		if (!is_array($context))
		{
			return null;
		}

		$system = $context['system'] ?? null;
		if (!is_array($system) || $system === [])
		{
			return null;
		}

		$rawUrl = $system['url'] ?? null;
		if (is_string($rawUrl) && $rawUrl !== '')
		{
			$system['url'] = (string)(new Uri($rawUrl))->toAbsolute();
		}

		$result = ['system' => $system];

		$custom = $context['custom'] ?? null;
		if (is_array($custom) && $custom !== [])
		{
			$result['custom'] = $custom;
		}

		// The whole tree is authored by the client and never passes the decoder, so any tag literal of
		// TagRegistry in it would reach the agent as an address its prompt declares confirmed.
		return IdPreservingDecoder::defuseResidualTagsDeep($result);
	}
}
