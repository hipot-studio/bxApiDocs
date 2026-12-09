<?php

namespace Bitrix\Bizproc\Internal\Grid\WorkflowTemplates;

use Bitrix\Bizproc\Internal\Config\PilotPublicationFeature;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\TemplateJournalGuard;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotPresence;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotTemplateSettings;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateTrackingService;
use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Public\Service\Analytics\EntryPoint;
use Bitrix\Bizproc\UI\UserView;
use Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate;
use Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate_Collection;
use Bitrix\Main\EO_User;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Uri;
use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Buttons\LinkTarget;
use Bitrix\UI\Buttons\Size;
use Bitrix\UI\Buttons\Tag;
use Bitrix\UI\Public\System\Label;
use CBPViewHelper;

final class WorkflowTemplateGridHelper
{
	public function __construct(
		private readonly PilotVersionRepository $pilotRepository = new PilotVersionRepository(),
		private readonly PilotPresence $pilotPresence = new PilotPresence(),
		private readonly PilotTemplateSettings $settings = new PilotTemplateSettings(),
		private readonly TemplateJournalGuard $journalGuard = new TemplateJournalGuard(),
		private readonly TemplateTrackingService $tracking = new TemplateTrackingService(),
	)
	{
	}

	public function createGridData(EO_WorkflowTemplate_Collection $collection): array
	{
		$pilotTemplateIds = $this->findPilotTemplateIds($collection);
		$commonVersionTemplateIds = $this->findTemplateIdsWithCommonVersion($collection);
		$isJournalOpen = $this->journalGuard->isOpen();
		$isTermShown = $isJournalOpen && $this->tracking->isRestricted();
		$data = [];

		foreach ($collection as $template)
		{
			/** @var EO_User $editor */
			$editor = $template->getUpdatedUser() ?? null;
			/** @var EO_User $creator */
			$creator = $template->getCreatedUser() ?? $template->getUser();
			/** @var EO_WorkflowTemplate $template */
			$trackingTill = $isTermShown ? $this->tracking->getActiveTill((int)$template->getId()) : null;
			$data[] = [
				'ID' => $template->getId(),
				'NAME' => $this->createNameCell($template, $trackingTill),
				'STATUS' => $this->createStatusCell(
					isset($pilotTemplateIds[$template->getId()]),
					isset($commonVersionTemplateIds[$template->getId()]),
				),
				'ACTIONS' => $this->createActionCell($template),
				'MODIFIED' => CBPViewHelper::formatDateTime($template->getModified()),
				'EDITOR' => $editor != null ? $this->createUserCell($editor) : null,
				'CREATOR' => $creator != null ? $this->createUserCell($creator) : null,
				'JOURNAL' => $isJournalOpen,
			];
		}

		return $data;
	}

	private function createNameCell(EO_WorkflowTemplate $template, ?int $trackingTill): array
	{
		return [
			'templateId' => $template->getId(),
			'name' => $template->getName(),
			'description' => $template->getDescription(),
			'trackingLabel' => $trackingTill !== null ? $this->createTrackingLabel($trackingTill) : null,
		];
	}

	/**
	 * Whom the template acts for, in words and nothing else. A publication for a chosen audience covers the
	 * common one instead of standing beside it: the audience is what tells this template from an ordinary
	 * published one, and who exactly is in it is answered by the editor.
	 *
	 * The three states are told apart by their wording alone - no colour, no fill, no badge. Almost every
	 * row of the list carries one and the same state, and a coloured column would have been the loudest
	 * thing on the page while saying the least.
	 */
	private function createStatusCell(bool $hasPilot, bool $hasCommonVersion): string
	{
		if ($hasPilot)
		{
			return $this->createStatusText('BIZPROC_TEMPLATE_GRID_STATUS_PILOT');
		}

		if ($hasCommonVersion)
		{
			return $this->createStatusText('BIZPROC_TEMPLATE_GRID_STATUS_PUBLISHED');
		}

		return $this->createStatusText('BIZPROC_TEMPLATE_GRID_STATUS_NOT_PUBLISHED');
	}

	private function createStatusText(string $phraseId): string
	{
		return (string)Loc::getMessage($phraseId);
	}

	/**
	 * The end of the journaling term of the template. A text, not a link: the journal is entered from the menu
	 * of the row.
	 */
	private function createTrackingLabel(int $till): string
	{
		$label = new Label\Label([
			'value' => (string)Loc::getMessage(
				'BIZPROC_TEMPLATE_GRID_TRACKING_LABEL',
				['#DATE#' => CBPViewHelper::formatDateTime(DateTime::createFromTimestamp($till))],
			),
			'style' => Label\Style::TINTED,
			'size' => Label\Size::SM,
		]);

		return $label->render();
	}

	/**
	 * The templates of the whole page a pilot acts on, asked in a single query.
	 *
	 * Two gates stand before that query and both cost nothing: with the feature off the mark is not shown at
	 * all, and on a portal without a single pilot there is nothing to look for - the counter of the
	 * pilots is a module option the kernel has already loaded.
	 *
	 * @return array<int, true> keyed by template id
	 */
	private function findPilotTemplateIds(EO_WorkflowTemplate_Collection $collection): array
	{
		if (!PilotPublicationFeature::isEnabled() || !$this->pilotPresence->hasAnyPilot())
		{
			return [];
		}

		return array_fill_keys(
			$this->pilotRepository->findTemplateIdsWithPilot($this->templateIdsOf($collection)),
			true,
		);
	}

	/**
	 * The templates of the whole page having a common version, asked in a single query.
	 *
	 * A template written before the feature existed has no revision stored, and its answer here is "the
	 * common version is there": back then publishing a template was what saving it did. The alternative
	 * would be to compute the fingerprint of the scheme, hashing the whole activity tree once per row.
	 *
	 * The price of that reading is a window: until `MarkStubsWithNoCommonVersionStepper` has walked the
	 * portal, a template created and never published has no revision either, and this column calls it
	 * published. `CommonRevisionWriter::hasCommonVersion()` answers such a stub correctly because it pays
	 * for the hash; here the answer of a whole page must cost one query.
	 *
	 * @return array<int, true> keyed by template id
	 */
	private function findTemplateIdsWithCommonVersion(EO_WorkflowTemplate_Collection $collection): array
	{
		$templateIds = $this->templateIdsOf($collection);
		$settings = $this->settings->getByTemplateIds($templateIds);

		$found = [];
		foreach ($templateIds as $templateId)
		{
			$revision = $settings[$templateId][PilotTemplateSettings::COMMON_SCHEME_REVISION] ?? null;
			if ($revision !== '')
			{
				$found[$templateId] = true;
			}
		}

		return $found;
	}

	/**
	 * @return int[]
	 */
	private function templateIdsOf(EO_WorkflowTemplate_Collection $collection): array
	{
		$templateIds = [];
		foreach ($collection as $template)
		{
			$templateIds[] = (int)$template->getId();
		}

		return $templateIds;
	}

	private function createActionCell(EO_WorkflowTemplate $template): string
	{
		$actionButton = new Button([
			'tag' => Tag::LINK,
			'color' => Color::PRIMARY,
			'size' => Size::SMALL,
			'className' => 'ui-text-underline-none bizproc-template-processes-grid-edit-link',
			'text' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_CHANGE_BUTTON'),
			'link' => EditorLink::url(EntryPoint::Templates, ['ID' => $template->getId()]),
			'air' => true,
			'style' => AirButtonStyle::FILLED,
			'target' => LinkTarget::LINK_TARGET_BLANK,
		]);

		return $actionButton->render();
	}

	private function createUserCell(EO_User $user): array
	{
		$userView = new UserView($user);
		$avatar = $userView->getUserAvatar();
		$emptyAvatar = (empty($avatar) ? 'empty' : '');
		$avatarStyle = (empty($avatar) ? '' : ' style="background-image: url(\'' . Uri::urnEncode($avatar) . '\')"');
		$fullName = $userView->getFullName();

		return [
			'visible' => $emptyAvatar,
			'style' => $avatarStyle,
			'userId' => $userView->getUserId(),
			'fullName' => $fullName,
		];
	}
}
