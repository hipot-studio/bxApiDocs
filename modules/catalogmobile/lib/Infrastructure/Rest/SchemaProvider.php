<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Wizard\Product;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardConfigDto;
use Bitrix\Rest\V3\Schema\ControllerData;
use Bitrix\Rest\V3\Schema\MethodDescription;

/**
 * Names the shape of the answer of the methods whose answer is not the entity of their resource.
 *
 * A resource is typed as a whole - the product of the wizard types the wizard - and the schema of every
 * one of its methods is built from that type by reflection. The configuration of the wizard is the one
 * method answering with dictionaries instead, so the documentation would otherwise promise the reader a
 * product where the method hands out stores, units of measure and permissions. The description of that
 * one method is therefore given here and replaces the reflected one: the platform merges what this
 * provider returns over the descriptions it built itself, matching them by the address of the method.
 *
 * Nothing else of the resource changes: creating and changing a product keep answering with the product,
 * and their descriptions keep coming from reflection.
 */
final class SchemaProvider extends \Bitrix\Rest\V3\Schema\SchemaProvider
{
	private const MODULE = 'catalogmobile';

	private const CONFIG_ACTION_URI = 'catalogmobile.wizard.product.get';

	/** Name of the action of the controller with the suffix the platform strips off. */
	private const CONFIG_METHOD = 'get';

	/**
	 * @return ControllerData[]
	 */
	public function getControllersData(): array
	{
		return [
			new ControllerData(
				module: self::MODULE,
				controllerFqcn: Product::class,
				methods: [
					new MethodDescription(
						module: self::MODULE,
						controllerFqcn: Product::class,
						method: self::CONFIG_METHOD,
						dtoFqcn: WizardConfigDto::class,
						scopes: self::scopesOf(self::CONFIG_ACTION_URI),
						actionUri: self::CONFIG_ACTION_URI,
					),
				],
			),
		];
	}

	/**
	 * Nothing here is built at run time: every shape this module answers with is a class of its own.
	 */
	public function getDataForDtoGeneration(): array
	{
		return [];
	}

	/**
	 * Every prefix of the address of the method, the way the platform derives the scopes of a method it
	 * found by reflection: a token granting the resource covers the methods under it.
	 *
	 * @return string[]
	 */
	private static function scopesOf(string $actionUri): array
	{
		$scopes = [];
		$scope = '';
		foreach (explode('.', $actionUri) as $part)
		{
			$scope = $scope === '' ? $part : $scope . '.' . $part;
			$scopes[] = $scope;
		}

		return $scopes;
	}
}
