<?php

namespace Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Item;

use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Item\Factory\HistoryItem;
use Bitrix\Crm\Timeline\Comment\EditorConfigProvider;
use Bitrix\Main\UI\Extension;
use CCrmOwnerType;

class Comment extends Item
{
	private const NEW_COMMENT_ID = 0;
	private const TEXT_EDITOR_EXTENSION = 'crm.timeline.editors.comment-text-editor';

	public function getId(): string
	{
		return 'comment';
	}

	public function getName(): string
	{
		return \Bitrix\Main\Localization\Loc::getMessage('CRM_TIMELINE_COMMENT');
	}

	public function isAvailable(): bool
	{
		return true;
	}

	/**
	 * The field of the add form comes with the card, as the editor of the message tab, and only when the new editor
	 * is on: the field is not in the rel of the menu bar, so a card with the old form does not load its code.
	 */
	public function loadAssets(): void
	{
		if ($this->isTextEditorEnabled())
		{
			Extension::load(self::TEXT_EDITOR_EXTENSION);
		}
	}

	protected function prepareSettings(): array
	{
		$isTextEditorEnabled = $this->isTextEditorEnabled();
		$settings = [
			'pinnedItemsLimit' => HistoryItem::MAX_PINNED_ITEMS_COUNT,
			'isTextEditorEnabled' => $isTextEditorEnabled,
		];

		// The add form gets the config of a new comment with the card, as the todo tab gets its settings, instead of
		// asking crm.timeline.commenteditor.getConfig for it; the config is the answer of the action for commentId = 0.
		if ($isTextEditorEnabled && $this->canGetEditorConfig())
		{
			$settings['textEditorConfig'] = $this->createEditorConfigProvider()->getConfig(self::NEW_COMMENT_ID);
		}

		return $settings;
	}

	private function isTextEditorEnabled(): bool
	{
		return $this->context->isCommentTextEditorEnabled() && $this->getEntityId() > 0;
	}

	/**
	 * The checks of CommentEditor::getConfigAction() for a new comment: the owner is defined and may be changed.
	 */
	private function canGetEditorConfig(): bool
	{
		$entityTypeId = $this->getEntityTypeId();
		$entityId = $this->getEntityId();
		if ($entityId <= 0 || !CCrmOwnerType::IsDefined($entityTypeId))
		{
			return false;
		}

		return $this->canUpdateOwner($entityTypeId, $entityId);
	}

	protected function canUpdateOwner(int $entityTypeId, int $entityId): bool
	{
		return Container::getInstance()->getUserPermissions()->item()->canUpdate($entityTypeId, $entityId);
	}

	protected function createEditorConfigProvider(): EditorConfigProvider
	{
		return new EditorConfigProvider();
	}
}
