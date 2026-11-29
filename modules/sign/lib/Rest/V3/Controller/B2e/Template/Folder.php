<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Controller\B2e\Template;

use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\TailResponse;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Rest\V3\Attribute\RequiresKeyScope;
use Bitrix\Sign\Rest\V3\Dto\B2e\TemplateFolderDto;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Rest\V3\Request\B2e\GetTemplateFolderRequest;
use Bitrix\Sign\Rest\V3\Request\B2e\TailTemplateFoldersRequest;
use Bitrix\Sign\Rest\V3\Service\B2e\TemplateFolderRestService;
use Bitrix\Sign\Rest\V3\SignRestController;
use Bitrix\Sign\Service\Container;

/**
 * Bundles name own companies of crm, so the key needs the crm scope next to the scope of the path, as the
 * list of templates does. Neither method is exported to MCP: a bundle is read only to be sent, and the send
 * is not exported.
 */
#[DtoType(TemplateFolderDto::class)]
#[RequiresKeyScope('crm')]
#[Title('Bundles of HR document templates')]
#[Description(
	'Bundles of company templates the owner of the key may send documents by, one document per template of '
	. 'a bundle, each sent by sign.b2e.template.send.'
)]
final class Folder extends SignRestController
{
	/** Global rights of the key owner an action needs; an action missing here is refused. */
	private const RIGHTS_BY_ACTION = [
		'tail' => [ActionDictionary::ACTION_B2E_TEMPLATE_READ],
		'get' => [ActionDictionary::ACTION_B2E_TEMPLATE_READ],
	];

	private const WHY_A_BUNDLE_IS_MISSING =
		'A bundle of the interface is missing here when it is inactive, holds more than 50 templates or refers '
		. 'to a template that no longer exists, or when one of its templates has no company, has a company that '
		. 'is not an own company of CRM or differs in company from the rest, may not be read by the owner of the '
		. 'key, or is inactive, not completed, hidden or started by an employee.'
	;

	private const SEND_SCENARIO =
		'Sending a bundle. The key needs the scopes sign.b2e and crm: the poll by sign.b2e.document.get of '
		. 'REST v2 needs sign.b2e, and a key with sign or sign.b2e.template in place of sign.b2e reaches tail, '
		. 'get and send but gets 401 insufficient_scope on the poll. Read the composition right before sending '
		. 'and call sign.b2e.template.send for every uid with an Idempotency-Key of its own. Do not repeat a call '
		. 'before its answer or the timeout of the client, and give it tens of seconds, not units: the send '
		. 'registers the document and uploads it to the signing service, and a repeat while the first call is '
		. 'still running is not protected. A proven pre-write refusal, such as REST rate limiting with 429, '
		. 'creates no document. 500, 503 and a client timeout have an unknown outcome: the document or external '
		. 'effects may remain despite best effort compensation. Check the portal before retrying; a new key or '
		. 'a retry without a cached successful answer may create a duplicate. A successful answer cached for '
		. 'the same key and byte-identical body is replayed without another send. Refreshing an OAuth token in '
		. 'the JSON body changes its hash and may cause 422 with the same key. A 200 with an incomplete answer '
		. 'means the document is sent: rely on its uid and read '
		. 'the members by sign.b2e.document.get of REST v2. A 5xx of a proxy or a fatal PHP error without a code '
		. 'of sign or REST v3 is not an answer of sign: the document may have been created, so do not repeat '
		. 'blindly, check the portal first. An unrecoverable refusal such as SIGN_B2E_MEMBER_ROLE_NOT_RESOLVED or '
		. 'SIGN_B2E_TEMPLATE_NOT_FOUND leaves the bundle incomplete: remove the cause and send the missing '
		. 'documents; stop the documents that are not needed and annul the signed ones. The send does not check '
		. 'the bundle again: a bundle changed after this call is sent as it was read.'
	;

	private readonly TemplateFolderRestService $service;
	/** @var \Closure(): bool */
	private readonly \Closure $isB2eAvailable;
	/** @var \Closure(): bool */
	private readonly \Closure $areTemplatesAvailable;
	/** @var \Closure(): bool */
	private readonly \Closure $isFolderGroupingAllowed;
	private readonly AccessControllerFactory $accessControllerFactory;

	/**
	 * The dispatcher passes the request alone.
	 *
	 * @param \Closure(): bool|null $isB2eAvailable
	 * @param \Closure(): bool|null $areTemplatesAvailable
	 * @param \Closure(): bool|null $isFolderGroupingAllowed
	 */
	public function __construct(
		?Request $request = null,
		?TemplateFolderRestService $service = null,
		?\Closure $isB2eAvailable = null,
		?\Closure $areTemplatesAvailable = null,
		?\Closure $isFolderGroupingAllowed = null,
		?AccessControllerFactory $accessControllerFactory = null,
	)
	{
		$this->service = $service ?? new TemplateFolderRestService();
		$this->isB2eAvailable = $isB2eAvailable ?? static fn(): bool => Storage::instance()->isB2eAvailable();
		$this->areTemplatesAvailable = $areTemplatesAvailable
			?? static fn(): bool => Feature::instance()->isDocumentTemplatesAvailable()
		;
		$this->isFolderGroupingAllowed = $isFolderGroupingAllowed
			?? static fn(): bool => Feature::instance()->isTemplateFolderGroupingAllowed()
		;
		$this->accessControllerFactory = $accessControllerFactory
			?? Container::instance()->getAccessControllerFactory()
		;

		parent::__construct($request);
	}

	#[McpTool(export: false)]
	#[Title('Sendable bundles of company templates')]
	#[Description(
		'The end of the list is hasMore = false only: an empty or short page with hasMore = true is not the end, '
		. 'ask for the next one. Bundles come by id ascending, and the cursor of the answer is the last bundle '
		. 'examined, a skipped one included: pass it back as it came, with field id and order ASC. The first '
		. 'call goes without a cursor or with value 0. cursor.limit is the number of bundles a call examines, '
		. 'from 1, and a larger one than 50 is cut to 50. An item carries the number of templates of the bundle, '
		. 'and sign.b2e.template.folder.get reads them. '
		. self::WHY_A_BUNDLE_IS_MISSING
	)]
	public function tailAction(TailTemplateFoldersRequest $request): TailResponse
	{
		return $this->service->tail($request);
	}

	#[McpTool(export: false)]
	#[Title('Templates of a sendable bundle')]
	#[Description(
		'The templates of a sendable bundle in the form of sign.b2e.template.list, newest first, by the id of an '
		. 'item of sign.b2e.template.folder.tail. A missing bundle, one the owner of the key may not read and one '
		. 'that is not sendable answer SIGN_B2E_TEMPLATE_FOLDER_NOT_FOUND alike. '
		. self::WHY_A_BUNDLE_IS_MISSING
		. ' '
		. self::SEND_SCENARIO
	)]
	public function getAction(GetTemplateFolderRequest $request): GetResponse
	{
		return $this->service->get($request);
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

		if (!($this->isFolderGroupingAllowed)())
		{
			throw SignRestException::fromCode(ErrorCode::TemplateFoldersUnavailable);
		}
	}

	/**
	 * The key owner must be a person: the system account of REST takes over the webhook and the groups of a fired
	 * employee.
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

	private function getCurrentUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
