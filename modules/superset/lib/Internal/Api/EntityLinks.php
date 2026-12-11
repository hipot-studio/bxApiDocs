<?php

namespace Bitrix\Superset\Internal\Api;

use Bitrix\Superset\Internal\Connector\SupersetInstance;
use Bitrix\Superset\Internal\RequestResult;

final class EntityLinks
{
	private const ENTITY_LINKS_API_LINK = '/api/v1/bitrix/entity_links/';

	public function __construct(
		private readonly SupersetInstance $connector,
	)
	{
	}

	public function setEntityLinks(array $map): RequestResult
	{
		return $this->connector->put(self::ENTITY_LINKS_API_LINK, $map);
	}
}
