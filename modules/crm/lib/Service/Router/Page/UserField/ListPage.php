<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\UserField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Component\SidePanelWrapper;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Routing\RoutingConfiguration;

final class ListPage extends AbstractPage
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
		$context = Context::fromRequest($this->request, $this->entityTypeId);
		if ($context === null)
		{
			throw new AccessDeniedException();
		}

		$detailUrl = Container::getInstance()->getRouter()->getUserFieldEditUrl($context->entityTypeId, 0);

		return new Component('bitrix:main.field.config.list', [
			'moduleId' => 'crm',
			'entityId' => $context->entityId,
			'detailUrl' => $detailUrl?->getUri(),
			'gridId' => 'crm-user-field-config-list-' . $context->entityTypeId,
		]);
	}

	public static function routes(): array
	{
		return [
			(new Route('type/{entityTypeId}/userfield/list/'))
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
			(new SidePanelAnchorRule('type/([1-9][0-9]*)/userfield/list/(?:\\?[^#]*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setCustomLeftBoundary(0)->setCacheable(false)->setAllowChangeHistory(false);
				}),
		];
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isUsePadding = false;
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new PermissionValidator(function (): bool {
				$context = Context::fromRequest($this->request, $this->entityTypeId);

				return $context !== null && Context::canRead($context->entityId);
			}),
		];
	}
}
