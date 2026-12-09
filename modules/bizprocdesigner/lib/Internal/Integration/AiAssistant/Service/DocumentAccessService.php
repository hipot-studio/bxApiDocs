<?php

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\BizprocDesigner\Internal\Entity\DocumentDescription;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Access answers of the AI-agent contour about a document type and a template of it.
 *
 * On the WORKFLOW pseudo type both legs of {@see OperationAuthorizationGuard} follow the rule of the editor for a
 * Nodes template: an admin, the owner of a started launched copy, or a holder of the template matrix canEdit on this
 * very template. Publication is not asked here: its own checks (PUBLISH) are what keeps a draft from going live.
 */
final readonly class DocumentAccessService
{
	private AiAgentProvider $aiAgentProvider;
	private TemplateEditAccess $templateEditAccess;

	public function __construct(
		?AiAgentProvider $aiAgentProvider = null,
		?TemplateEditAccess $templateEditAccess = null,
	)
	{
		$this->aiAgentProvider = $aiAgentProvider
			?? ServiceLocator::getInstance()->get(AiAgentProvider::class);
		$this->templateEditAccess = $templateEditAccess ?? new TemplateEditAccess();
	}

	public function canCreate(int $userId, DocumentDescription $documentType): bool
	{
		return \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateWorkflow,
			$userId,
			$documentType->toBizprocComplexType(),
		);
	}

	/**
	 * The legacy half of the creation gate of the contour: whether the document type lets the user author a
	 * template of it at all, before the Nodes CREATE is asked.
	 *
	 * The WORKFLOW pseudo type has no such half for a Nodes template: its CreateWorkflow is admin-only (fix #2) and
	 * the editor creates a Nodes template there on the Nodes matrix alone, so the answer is yes and the matrix
	 * decides. Every real document type keeps the legacy CreateWorkflow ({@see self::canCreate()}).
	 */
	public function legacyCreationGateAllows(int $userId, DocumentDescription $documentType): bool
	{
		if ($this->isWorkflowPseudoType($documentType))
		{
			return true;
		}

		return $this->canCreate($userId, $documentType);
	}

	/**
	 * Whether the user may read the elements of this document type, which is what reading its field schema
	 * asks for.
	 *
	 * Deliberately weaker than {@see self::canCreate()}: authoring a template of a type is a configuration
	 * right, while reading the codes of its fields is the right to see its items. For crm this lands on
	 * canReadItems() of the entity type, true for anyone with access to at least one of its funnels. The
	 * asymmetry is accepted on purpose (BRIEF § 6.2, § 15.11) - the stricter right would close the agent to
	 * everyone without administrative rights in crm, and what is disclosed is the structure of the entity and
	 * never the values of its records.
	 *
	 * Asked once per entity by whoever filters a field list by it ({@see RelatedDocumentFieldPolicy}): a check
	 * per field would run hundreds of identical permission lookups for one answer.
	 */
	public function canViewDocumentType(int $userId, DocumentDescription $documentType): bool
	{
		return \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::ViewWorkflow,
			$userId,
			$documentType->toBizprocComplexType(),
		);
	}

	/**
	 * Type-aware authoring guard for the AI-agent integration, the document leg of
	 * {@see OperationAuthorizationGuard}.
	 *
	 * On the WORKFLOW pseudo type the legacy CreateWorkflow is admin-only (fix #2) and says nothing about a concrete
	 * Nodes template, so the leg answers by the predicate the editor applies to that template instead
	 * ({@see self::canAuthorWorkflowTemplate()}): an admin, the owner of their own started launched copy, or a holder
	 * of the template matrix canEdit on this very Nodes template. A template id that names no such template - zero, a
	 * missing row, a system or a non-Nodes one, a template outside the scope - is refused to a non-admin.
	 *
	 * For real document types (CRM/tasks general designer) it stays the legacy CreateWorkflow check.
	 *
	 * @param int $templateId Template id (only consulted for the WORKFLOW pseudo type).
	 * @param bool $isUserAdmin Whether the acting user is an admin (full bypass on the pseudo type).
	 */
	public function canManageDocument(
		int $userId,
		DocumentDescription $documentType,
		int $templateId,
		bool $isUserAdmin,
	): bool
	{
		if ($this->isWorkflowPseudoType($documentType))
		{
			return $this->canAuthorWorkflowTemplate($userId, $templateId, $isUserAdmin);
		}

		return $this->canCreate($userId, $documentType);
	}

	/**
	 * The template ACL on top of the document guard, for the paths of the external agent that address a
	 * template of the editor. The agent writes into the very draft a person is editing, and the graph of that
	 * draft travels back to whoever holds the lease of the template; both belong to the right to edit that
	 * template, which the wide CreateWorkflow right of the document type is not.
	 *
	 * On the WORKFLOW pseudo type the leg asks the same predicate as the document leg
	 * ({@see self::canAuthorWorkflowTemplate()}) and asks it itself, never relying on the other leg having been
	 * asked: the matrix alone would refuse the owner of a launched copy and an admin known only to the bizproc
	 * template admins, both of whom the rule admits. The admin flag is read on that type only. A template that
	 * has no id yet has no ACL either - its creation is the boundary of canManageDocument.
	 *
	 * @param bool $isUserAdmin Whether the acting user is an admin, as resolved by the caller (WORKFLOW only).
	 */
	public function canEditTemplate(
		int $userId,
		DocumentDescription $documentType,
		int $templateId,
		bool $isUserAdmin = false,
	): bool
	{
		if ($templateId <= 0)
		{
			return true;
		}

		if ($this->isWorkflowPseudoType($documentType))
		{
			return $this->canAuthorWorkflowTemplate($userId, $templateId, $isUserAdmin);
		}

		$tpl = $this->templateEditAccess->resolve($templateId);

		return $tpl !== null && $this->templateEditAccess->canEdit($tpl, $userId);
	}

	/**
	 * Whether the user may author this template of the WORKFLOW pseudo type - the rule of the editor for a Nodes
	 * template, so the agent contour is no wider and no narrower than the editor:
	 *  - an admin (the admin group or the bizproc template admins, resolved by the caller);
	 *  - the owner of their own started launched AI-agent copy (ACTIVATED_BY, requireStarted), whom the matrix may
	 *    know nothing about;
	 *  - a holder of the template matrix canEdit (EDIT or PUBLISH in the scope "all" / this template / own) on this
	 *    very non-system Nodes template.
	 *
	 * The risk of a global "collector" template (fix #2) is bounded by PUBLISH, which this predicate never asks:
	 * EDIT writes a draft only, and the graph becomes live through the publication checks alone.
	 */
	private function canAuthorWorkflowTemplate(int $userId, int $templateId, bool $isUserAdmin): bool
	{
		if ($isUserAdmin)
		{
			return true;
		}

		if ($this->aiAgentProvider->canManageLaunchedTemplate(
			$templateId,
			$userId,
			isUserAdmin: false,
			requireStarted: true,
		))
		{
			return true;
		}

		if ($templateId <= 0)
		{
			return false;
		}

		$tpl = $this->templateEditAccess->resolve($templateId);

		return $tpl !== null
			&& $tpl->getType() === WorkflowTemplateType::Nodes->value
			&& $this->templateEditAccess->canEdit($tpl, $userId)
		;
	}

	private function isWorkflowPseudoType(DocumentDescription $documentType): bool
	{
		return $documentType->toBizprocComplexType() === Workflow::getComplexType();
	}
}
