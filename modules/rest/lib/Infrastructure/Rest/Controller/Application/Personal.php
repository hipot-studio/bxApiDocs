<?php

declare(strict_types=1);

namespace Bitrix\Rest\Infrastructure\Rest\Controller\Application;

use Bitrix\Main;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\Infrastructure\Rest\Controller\CommandRunner;
use Bitrix\Rest\Infrastructure\Rest\Dto\Application\AppDto;
use Bitrix\Rest\Infrastructure\Rest\Dto\Application\AppDtoMapper;
use Bitrix\Rest\Infrastructure\Rest\Request\Application\UpdatePersonalAppRequest;
use Bitrix\Rest\Infrastructure\Rest\Request\InstallApplicationRequest;
use Bitrix\Rest\Infrastructure\Rest\Response\Application\InstallAppResponse;
use Bitrix\Rest\Infrastructure\Rest\Scopes\RestDeveloper;
use Bitrix\Rest\Internal\Entity\Application\AppInstallCompletionMode;
use Bitrix\Rest\Public\Command\Application\InstallPersonalAppCommand;
use Bitrix\Rest\Public\Command\Application\RenamePersonalAppCommand;
use Bitrix\Rest\Public\Command\Application\UninstallPersonalAppCommand;
use Bitrix\Rest\Public\Provider\ApplicationProvider;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Scope;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\UpdateResponse;

#[DtoType(AppDto::class)]
final class Personal extends RestController
{
	use CommandRunner;

	private AppDtoMapper $mapper;

	public function __construct(?Main\Request $request = null)
	{
		parent::__construct($request);
		$this->mapper = new AppDtoMapper();
	}

	#[Title(new LocalizableMessage(code: 'REST_INFRASTRUCTURE_REST_CONTROLLER_APPLICATION_PERSONAL_INSTALLACTION_TITLE', phraseSrcFile: __FILE__))]
	#[Description('
		Request example:
		{
			"title": "Test application",
			"handlerUrl": "https://example.com",
			"installUrl": "https://example.com/install",
			"installCompletionMode": "deferred",
			"scopes": ["crm"],
			"mobile": false,
			"menuTitles": {
				"en": "Test application"
			}
		}
	')]
	#[Scope(RestDeveloper::SCOPE)]
	public function installAction(
		InstallApplicationRequest $request,
		ApplicationProvider $applicationProvider,
	): InstallAppResponse
	{
		$userId = (int)$this->getCurrentUser()->getId();
		$installUrl = trim((string)($request->installUrl ?? ''));
		$onlyApi = AppInstallCompletionMode::isApiOnly($request->menuTitles);

		$result = $this->runCommand(new InstallPersonalAppCommand(
			userId: $userId,
			appClientId: $request->clientId,
			title: $request->title,
			scopes: $request->scopes,
			handlerUrl: $request->handlerUrl,
			installUrl: $installUrl,
			onlyApi: $onlyApi,
			mobile: $request->mobile,
			menuTitles: $request->menuTitles,
			attributes: $request->attributes,
			applicationToken: empty($request?->applicationToken) ? null : (string)$request->applicationToken,
			installCompletionMode: AppInstallCompletionMode::resolve($installUrl, $onlyApi, $request->installCompletionMode),
		));

		$resultApp = reset($result->getData());

		if (!$resultApp->isInstalled())
		{
			return new InstallAppResponse(
				app: $this->mapper->toDto($resultApp),
				oauthToken: null,
			);
		}

		$oauthToken = $applicationProvider->getOAuthToken(
			clientId: $resultApp->getClientId(),
			scope: $resultApp->getScope(),
			userId: $userId,
		);

		return new InstallAppResponse(
			app: $this->mapper->toDto($resultApp, includeSecret: true),
			oauthToken: $this->mapper->toOAuthTokenDto($oauthToken),
		);
	}

	#[Title(new LocalizableMessage(code: 'REST_INFRASTRUCTURE_REST_CONTROLLER_APPLICATION_PERSONAL_UPDATEACTION_TITLE', phraseSrcFile: __FILE__))]
	#[Description('
		Request example:
		{
			"id": "local.69b9196bdbd793.03286491",
			"fields": {
				"title": "Updated application",
				"menuTitles": {
					"en": "Updated application"
				}
			}
		}
	')]
	#[Scope(RestDeveloper::SCOPE)]
	public function updateAction(UpdatePersonalAppRequest $request): UpdateResponse
	{
		$request->fields->convertToDto();
		$items = $request->fields->getItems();

		$result = $this->runCommand(new RenamePersonalAppCommand(
			userId: (int)$this->getCurrentUser()->getId(),
			clientId: $request->id,
			title: $items['title'] ?? null,
			menuTitles: $items['menuTitles'] ?? [],
		));

		return new UpdateResponse($result->isSuccess());
	}

	#[Title(new LocalizableMessage(code: 'REST_INFRASTRUCTURE_REST_CONTROLLER_APPLICATION_PERSONAL_UNINSTALLACTION_TITLE', phraseSrcFile: __FILE__))]
	#[Description('
		Request example:
		{
			"clientId": "local.69b9196bdbd793.03286491"
		}
	')]
	#[Scope(RestDeveloper::SCOPE)]
	public function uninstallAction(
		string $clientId,
	): DeleteResponse
	{
		$this->runCommand(new UninstallPersonalAppCommand(
			userId: (int)$this->getCurrentUser()->getId(),
			clientId: $clientId,
		));

		return new DeleteResponse();
	}
}
