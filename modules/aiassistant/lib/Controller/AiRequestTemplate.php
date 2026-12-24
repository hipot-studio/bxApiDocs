<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\AiRequestTemplateFeatureFilter;
use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\AiAssistant\RequestTemplate\Service\CatalogService;
use Bitrix\AiAssistant\RequestTemplate\Service\FavoriteService;
use Bitrix\AiAssistant\RequestTemplate\Service\PersonalTemplateService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Request;
use Bitrix\Main\Result;

/**
 * The seven catalog actions of the launch contract.
 *
 * The controller decides nothing of its own: it names the caller, hands the call to the service of
 * the domain and turns one Result into one answer. Every refusal the client sees therefore carries
 * a code of {@see ErrorCode}, and the envelope around it - status, data, errors - is built by the
 * Engine.
 *
 * All seven are POST: six of them change something, and the picker is the one read that carries the
 * whole catalog of a person, which is not a thing to leave in a browser history.
 */
final class AiRequestTemplate extends Controller
{
	private const POST_ACTIONS = [
		'picker',
		'search',
		'get',
		'create',
		'update',
		'delete',
		'toggleFavorite',
	];

	private const TRUE_FLAG_VALUES = [true, 1, '1', 'true'];
	private const FALSE_FLAG_VALUES = [false, 0, '0', 'false'];

	private readonly CatalogService $catalogService;
	private readonly PersonalTemplateService $personalTemplateService;
	private readonly FavoriteService $favoriteService;

	public function __construct(
		?Request $request = null,
		?CatalogService $catalogService = null,
		?PersonalTemplateService $personalTemplateService = null,
		?FavoriteService $favoriteService = null,
	)
	{
		parent::__construct($request);

		$locator = ServiceLocator::getInstance();
		$this->catalogService = $catalogService ?? $locator->get(CatalogService::class);
		$this->personalTemplateService = $personalTemplateService ?? $locator->get(PersonalTemplateService::class);
		$this->favoriteService = $favoriteService ?? $locator->get(FavoriteService::class);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\CloseSession(),
			new AiRequestTemplateFeatureFilter(),
		];
	}

	public function configureActions(): array
	{
		$configuration = [];
		foreach (self::POST_ACTIONS as $action)
		{
			$configuration[$action] = [
				'-prefilters' => [ActionFilter\HttpMethod::class],
				'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
			];
		}

		return $configuration;
	}

	public function pickerAction(?string $source = null): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->catalogService->picker($userId, $source));
	}

	public function searchAction(string $query, ?string $source = null): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->catalogService->search($userId, $query, $source));
	}

	public function getAction(string $id): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->catalogService->get($userId, $id));
	}

	public function createAction(string $title, string $instruction): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->personalTemplateService->create($userId, $title, $instruction));
	}

	public function updateAction(string $id, string $title, string $instruction): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->personalTemplateService->update($userId, $id, $title, $instruction));
	}

	public function deleteAction(string $id): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->personalTemplateService->delete($userId, $id));
	}

	public function toggleFavoriteAction(string $id, bool $isFavorite): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		$isFavorite = $this->readStrictFlag('isFavorite', $isFavorite);

		return $this->buildResponse($this->favoriteService->toggle($userId, $id, $isFavorite));
	}

	/**
	 * The Engine binds the raw value and PHP casts it to bool on the call, so "false" of a form post
	 * would arrive as true. The raw value is read back from the arguments of the current action;
	 * a direct call of the action has no current action, and its bool is taken as it is.
	 *
	 * @throws BinderArgumentException for a value that is not one of the accepted spellings
	 */
	private function readStrictFlag(string $name, bool $boundValue): bool
	{
		// Only run() sets the source parameters, and getCurrentAction() throws outside of it.
		$isRunByEngine = $this->getSourceParametersList() !== null;
		$arguments = $isRunByEngine ? $this->getCurrentAction()->getArguments() : [];
		$rawValue = array_key_exists($name, $arguments) ? $arguments[$name] : $boundValue;

		if (in_array($rawValue, self::TRUE_FLAG_VALUES, true))
		{
			return true;
		}

		if (in_array($rawValue, self::FALSE_FLAG_VALUES, true))
		{
			return false;
		}

		throw new BinderArgumentException(
			"Invalid value {{$rawValue}} to match with parameter {{$name}}. Should be value of type bool.",
			$name,
		);
	}

	/**
	 * A refusal without an authenticated caller keeps to the codes of the contract: the client has
	 * one branch for them, and the prefilter of authentication has already answered in production.
	 */
	private function getCurrentUserId(): ?int
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId > 0)
		{
			return $userId;
		}

		$this->addError(ErrorCode::AccessDenied->toError());

		return null;
	}

	/**
	 * @return array<string, mixed>|null the data of the Result, or null with its errors moved onto
	 *                                   the controller for the Engine to put into the envelope
	 */
	private function buildResponse(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}
