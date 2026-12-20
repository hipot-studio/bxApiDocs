<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Method;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\AccessCodes;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemFilter;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ExternalTokenRepository;
use Bitrix\Vibecodeconnector\Internal\Service\App\AppApiKeyVersion;
use Bitrix\Vibecodeconnector\Internal\Service\Auth\CloudSharedVerifier;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi\OpenApiMethodExtractor;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi\OpenApiValueConverter;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Vibecode\CatalogItemApiClient;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;

final class CallCatalogItemMethodCommandHandler
{
	private readonly CatalogItemApiClient $appApi;
	private readonly PortalUserProvider $users;

	public function __construct(
		?CatalogItemApiClient $appApi = null,
		?PortalUserProvider $users = null,
		private readonly CloudSharedVerifier $cloudSlot = new CloudSharedVerifier(),
	)
	{
		$this->appApi = $appApi ?? ServiceLocator::getInstance()->get(CatalogItemApiClient::class);
		$this->users = $users ?? ServiceLocator::getInstance()->get(PortalUserProvider::class);
	}

	public function __invoke(CallCatalogItemMethodCommand $command): Result
	{
		$result = new Result();

		if (!ServiceLocator::getInstance()->get(AvailabilityService::class)->isAppApiNodeEnabled())
		{
			return $result->addError(new Error(
				'The node of the app API is not supported by bizproc',
				CallCatalogItemMethodCommand::ERROR_UNAVAILABLE,
			));
		}

		if (!OpenApiMethodExtractor::isValidMethod($command->method))
		{
			return $result->addError(new Error(
				'The method is not in the format "COMMAND /path"',
				CallCatalogItemMethodCommand::ERROR_METHOD_INVALID,
			));
		}

		$appId = $command->catalogItemId;
		$itemRepository = new CatalogItemRepository();
		$item = $itemRepository->getById($appId);
		if (!$item || $item->isDeactivated())
		{
			return $result->addError(new Error(
				'The solution is removed',
				CallCatalogItemMethodCommand::ERROR_APP_REMOVED,
			));
		}

		if ((string)$item->getExternalApiUrl() === '')
		{
			return $result->addError(new Error(
				'The solution has no external API',
				CallCatalogItemMethodCommand::ERROR_NO_EXTERNAL_API,
			));
		}

		if ($command->apiKeyId <= 0)
		{
			return $result->addError(new Error('The node has no token', CallCatalogItemMethodCommand::ERROR_TOKEN_EMPTY));
		}

		$token = (new ExternalTokenRepository())->getById($command->apiKeyId);
		if (
			!$token
			|| !(new AppApiKeyVersion())->isCurrent($token)
			|| $token->getCatalogItemId() !== $appId
		)
		{
			return $result->addError(new Error(
				'The token is revoked',
				CallCatalogItemMethodCommand::ERROR_TOKEN_REVOKED,
			));
		}

		$ownerId = $token->getUserId();
		if ($command->apiKeyOwnerId !== $ownerId)
		{
			return $result->addError(new Error(
				'The token is revoked',
				CallCatalogItemMethodCommand::ERROR_TOKEN_REVOKED,
			));
		}

		$isAccessible = $this->users->isActive($ownerId)
			&& $itemRepository->exists(
				(new CatalogItemFilter())
					->accessibleToUser($ownerId, (new AccessCodes())->getUserCodes($ownerId))
					->appsOnly([$appId], $this->cloudSlot->isSlotAvailable()),
			);
		if (!$isAccessible)
		{
			return $result->addError(new Error(
				'The token owner has no access to the solution',
				CallCatalogItemMethodCommand::ERROR_OWNER_NO_ACCESS,
			));
		}

		$methodSchema = $command->methodSchema;
		$inputSchema = is_array($methodSchema['parameters'] ?? null) ? $methodSchema['parameters'] : [];
		$converted = (new OpenApiValueConverter())->toRequest($inputSchema, $command->input);
		if (!$converted->isSuccess())
		{
			return $result->addErrors($converted->getErrors());
		}

		[$httpMethod, $pathTemplate] = array_pad(explode(' ', $command->method, 2), 2, '');
		$payload = $converted->getData()['payload'];
		$client = $this->appApi;

		$request = $client->prepareRequest($httpMethod, $pathTemplate, $inputSchema, $payload);
		if (!$request->isSuccess())
		{
			return $result->addErrors($request->getErrors());
		}

		$secret = $token->getToken();

		return $result->setData([
			'call' => static fn(string $eventToken): Result => $client->call(
				$item,
				$secret,
				$httpMethod,
				$pathTemplate,
				$inputSchema,
				$payload,
				$eventToken,
			),
		]);
	}
}
