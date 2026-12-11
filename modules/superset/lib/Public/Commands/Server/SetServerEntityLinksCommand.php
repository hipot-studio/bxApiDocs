<?php

namespace Bitrix\Superset\Public\Commands\Server;

use Bitrix\Main\Result;
use Bitrix\Superset\Internal\Services\EntityLinksService;
use Bitrix\Superset\Public\Commands\Support\AbstractServerCommand;
use Bitrix\Superset\Public\Dto\ServerReferenceDto;

final class SetServerEntityLinksCommand extends AbstractServerCommand
{
	/**
	 * @param ServerReferenceDto $server
	 * @param array $map Map of entity links:
	 *        {version, entities: {<type>: {title, url}}, fields: {<table>: {<field>: <type>}}}.
	 */
	public function __construct(
		public readonly ServerReferenceDto $server,
		public readonly array $map,
	)
	{
	}

	protected function execute(): Result
	{
		return (new EntityLinksService($this->resolveServer($this->server)))->setEntityLinks($this->map);
	}
}
