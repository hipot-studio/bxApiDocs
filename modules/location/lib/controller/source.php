<?php

namespace Bitrix\Location\Controller;

use Bitrix\Location\Infrastructure\Service\ErrorService;
use Bitrix\Location\Service;
use Bitrix\Location\Source\Osm\OsmSource;
use Bitrix\Main\Engine\ActionFilter\Cors;

/**
 * Class Source
 * @package Bitrix\Location\Controller
 * Facade
 */
class Source extends \Bitrix\Main\Engine\Controller
{
	protected function init()
	{
		parent::init();
		ErrorService::getInstance()->setThrowExceptionOnError(true);
	}

	protected function getDefaultPreFilters()
	{
		return [];
	}

	/**
	 * Returns the current source code and its JS params.
	 *
	 * @param string $rejectedToken OSM token that the client reports as rejected: the server checks it with the gateway
	 * and replaces it only if the gateway rejects it.
	 * @return array
	 */
	public function getPropsAction(string $rejectedToken = ''): array
	{
		$sourceCode = '';
		$sourceParams = [];

		if($source = Service\SourceService::getInstance()->getSource())
		{
			if ($rejectedToken !== '' && $source instanceof OsmSource)
			{
				$source->checkRejectedToken($rejectedToken);
			}

			$sourceCode = $source->getCode();
			$sourceParams = $source->getJSParams();
		}

		return [
			'sourceCode' => $sourceCode,
			'sourceParams' => $sourceParams
		];
	}
}
