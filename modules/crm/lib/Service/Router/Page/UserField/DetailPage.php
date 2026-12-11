<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\UserField;

use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Routing\RoutingConfiguration;

final class DetailPage extends AbstractPage
{
	public function __construct(
		private readonly int $entityTypeId,
		HttpRequest $request,
		?Scope $currentScope,
	)
	{
		parent::__construct($request, $currentScope);
	}

	public function component(): Contract\Component
	{
		$context = Context::fromRequest($this->request, $this->entityTypeId, true);
		if ($context === null)
		{
			throw new AccessDeniedException();
		}

		return new Component('bitrix:main.field.config.detail', [
			'moduleId' => 'crm',
			'entityId' => $context->entityId,
			'fieldId' => $context->fieldId,
			'contextParams' => $context->categoryId !== null ? ['CATEGORY_ID' => $context->categoryId] : [],
		]);
	}

	public static function routes(): array
	{
		return [
			(new Route('type/{entityTypeId}/userfield/edit/'))
				->configure(static function (RoutingConfiguration $configuration): void {
					$configuration->where('entityTypeId', '[1-9][0-9]*');
				}),
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm, Scope::AutomatedSolution, Scope::Automation];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('type/([1-9][0-9]*)/userfield/edit/(?:\\?[^#]*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setWidth(920)->setCacheable(false)->setAllowChangeHistory(false);
				}),
		];
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new PermissionValidator(function (): bool {
				$context = Context::fromRequest($this->request, $this->entityTypeId, true);

				return $context !== null && Context::canRead($context->entityId);
			}),
		];
	}
}
