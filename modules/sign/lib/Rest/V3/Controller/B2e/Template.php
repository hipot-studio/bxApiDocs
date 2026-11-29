<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Controller\B2e;

use Bitrix\Main\HttpRequest;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Rest\V3\Attribute\NoBatch;
use Bitrix\Sign\Rest\V3\Attribute\RequiresKeyScope;
use Bitrix\Sign\Rest\V3\Dto\B2e\TemplateDto;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Rest\V3\Request\B2e\ListTemplatesRequest;
use Bitrix\Sign\Rest\V3\Request\B2e\SendByTemplateRequest;
use Bitrix\Sign\Rest\V3\Service\B2e\TemplateRestService;
use Bitrix\Sign\Rest\V3\SignRestController;
use Bitrix\Sign\Service\Container;

/**
 * The list names own companies of crm and the send creates a smart document of crm, so the key needs
 * the crm scope next to the scope of the path, as sign.b2e.document.* of REST v2 does.
 *
 * Neither method is exported to MCP: a send is irreversible and legally binding, the interface has a
 * person confirm it, and an agent has no such step; the list gives an agent nothing without the send.
 */
#[DtoType(TemplateDto::class)]
#[RequiresKeyScope('crm')]
#[Title('HR document templates')]
#[Description(
	'Company templates of HR documents the owner of the key may send, and sending a document by one of '
	. 'them to an employee. The state of a sent document is read by sign.b2e.document.get.'
)]
final class Template extends SignRestController
{
	/** Global rights of the key owner an action needs; an action missing here is refused. */
	private const RIGHTS_BY_ACTION = [
		'list' => [ActionDictionary::ACTION_B2E_TEMPLATE_READ],
		'send' => [
			ActionDictionary::ACTION_B2E_DOCUMENT_ADD,
			ActionDictionary::ACTION_B2E_DOCUMENT_READ,
			ActionDictionary::ACTION_B2E_DOCUMENT_EDIT,
		],
	];

	private readonly TemplateRestService $service;
	/** @var \Closure(): bool */
	private readonly \Closure $isB2eAvailable;
	/** @var \Closure(): bool */
	private readonly \Closure $areTemplatesAvailable;
	private readonly AccessControllerFactory $accessControllerFactory;

	/**
	 * The dispatcher builds the controller with the request alone (ControllerBuilder::build()), so the
	 * rest is injectable and defaults to the production one.
	 *
	 * @param \Closure(): bool|null $isB2eAvailable
	 * @param \Closure(): bool|null $areTemplatesAvailable
	 */
	public function __construct(
		?Request $request = null,
		?TemplateRestService $service = null,
		?\Closure $isB2eAvailable = null,
		?\Closure $areTemplatesAvailable = null,
		?AccessControllerFactory $accessControllerFactory = null,
	)
	{
		$this->service = $service ?? new TemplateRestService();
		$this->isB2eAvailable = $isB2eAvailable ?? static fn(): bool => Storage::instance()->isB2eAvailable();
		$this->areTemplatesAvailable = $areTemplatesAvailable
			?? static fn(): bool => Feature::instance()->isDocumentTemplatesAvailable()
		;
		$this->accessControllerFactory = $accessControllerFactory
			?? Container::instance()->getAccessControllerFactory()
		;

		parent::__construct($request);
	}

	#[McpTool(export: false)]
	#[Title('Sendable company templates')]
	#[Description(
		'Completed company templates in use that the owner of the key may read, newest first. A page holds '
		. 'up to 50 templates and a larger limit is cut to 50, so the last page is the one shorter than '
		. 'the smaller of the limit and 50.'
	)]
	public function listAction(ListTemplatesRequest $request): ListResponse
	{
		return $this->service->list($request, $this->getRequestedPage());
	}

	#[Idempotent]
	#[NoBatch]
	#[McpTool(export: false)]
	#[Title('Send a document by a company template')]
	#[Description(
		'Creates a document from the template for the employee to sign and starts it, the responsible '
		. 'defaulting to the owner of the key. The answer carries the document uid to poll '
		. 'sign.b2e.document.get with. A repeat with the same Idempotency-Key header and body replays the '
		. 'answer of a successful first call instead of sending a second document.'
	)]
	public function sendAction(SendByTemplateRequest $request): GetResponse
	{
		return $this->service->send($request, $this->getCurrentUserId(), $this->getResponseLanguage());
	}

	protected function checkAvailability(): void
	{
		if (!($this->isB2eAvailable)())
		{
			throw SignRestException::fromCode(ErrorCode::B2eUnavailable);
		}

		if (!($this->areTemplatesAvailable)())
		{
			throw SignRestException::fromCode(ErrorCode::TemplatesUnavailable);
		}
	}

	/**
	 * The key owner becomes the sender of a document and by default its responsible, so it must be a
	 * person. An account kept for no person may hold the rights all the same: the system account of REST
	 * takes over the webhook of a fired employee together with the groups of the former owner.
	 */
	protected function checkActionRights(string $action): void
	{
		$rights = self::RIGHTS_BY_ACTION[$action] ?? null;
		$keyOwnerId = $this->getCurrentUserId();
		if ($rights === null || !$this->isPerson($keyOwnerId))
		{
			throw SignRestException::fromCode(ErrorCode::B2eAccessDenied);
		}

		$accessController = $this->accessControllerFactory->createByUserId($keyOwnerId);
		if ($accessController === null)
		{
			throw SignRestException::fromCode(ErrorCode::B2eAccessDenied);
		}

		foreach ($rights as $right)
		{
			if (!$accessController->check($right))
			{
				throw SignRestException::fromCode(ErrorCode::B2eAccessDenied);
			}
		}
	}

	/**
	 * The core structure of the pagination keeps no page number, see TemplateRestService::list(). The
	 * body is read after the request has checked it, so a page is an integer or a string of digits.
	 */
	private function getRequestedPage(): ?int
	{
		$httpRequest = $this->getRequest();
		$pagination = $httpRequest instanceof HttpRequest ? $httpRequest->getJsonList()->get('pagination') : null;
		$page = is_array($pagination) ? ($pagination['page'] ?? null) : null;

		return $page === null ? null : (int)$page;
	}

	private function getCurrentUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
