<?php


namespace Bitrix\Crm\Kanban;


use Bitrix\Crm\Activity\ToDo\ActionMenuSettings\ActionMenuSettingsProvider;
use Bitrix\Crm\Activity\ToDo\CalendarSettings\CalendarSettingsProvider;
use Bitrix\Crm\Activity\ToDo\ColorSettings\ColorSettingsProvider;
use Bitrix\Crm\Kanban;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldDescriptionResolver;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use CUserOptions;

class Desktop extends Kanban
{
	/**
	 * @param array $status
	 * @return bool
	 */
	protected function isDropZone(array $status = []): bool
	{
		if ($this->viewMode === ViewMode::MODE_DEADLINES)
		{
			return false;
		}

		return parent::isDropZone($status);
	}

	protected function getPathToImport(): string
	{
		if (!empty($this->params['PATH_TO_IMPORT']))
		{
			$uriImport = new Uri($this->params['PATH_TO_IMPORT']);
			$importUriParams = [
				'from' => 'kanban',
			];
			if ($this->entity->getCategoryId() > 0)
			{
				$importUriParams['category_id'] = $this->entity->getCategoryId();
			}
			$uriImport->addParams($importUriParams);
			return $uriImport->getUri();
		}

		return '';
	}

	protected function prepareComponentParams(array &$params): void
	{
		parent::prepareComponentParams($params);
		$params['PATH_TO_IMPORT'] = $this->getPathToImport();
	}

	public function getItemsConfig(array $params = []): array
	{
		if ($this->getApiVersion() <= 1)
		{
			return [];
		}

		$result = [
			'fields' => $this->getFieldsConfig(),
			'users' => $this->getUsersData($params['userIds'] ?? null),
			'shouldShowTooltips' => (bool)CUserOptions::GetOption(
				'crm',
				'should_show_tooltips_kanban',
				true,
			),
		];

		if ($params['fullConfig'] ?? true)
		{
			$entity = $this->getEntity();

			$pingSettingsInfo = $entity->prepareMultipleItemsPingSettings(
				$entity->getTypeId(),
				$params['categoryId'] ?? null,
			);

			$fieldsList = $entity->getDisplayedFieldsList();

			$result = array_merge(
				$result,
				[
					'pingSettings' => $pingSettingsInfo[$params['categoryId']] ?? null,
					'calendarSettings' => (new CalendarSettingsProvider())->fetchForJsComponent(),
					'colorSettings' => (new ColorSettingsProvider())->fetchForJsComponent(),
					'actionMenuSettings' => (new ActionMenuSettingsProvider($entity->getTypeId()))
						->fetchForJsComponent(),
					'showLastActivityTime' => isset($fieldsList['LAST_ACTIVITY_BY_TIME']),
					'showLastActivityUserAvatar' => isset($fieldsList['LAST_ACTIVITY_BY_USER_AVATAR']),
				],
			);
		}

		return $result;
	}

	private function getFieldsConfig(): array
	{
		$fields = [];
		$displayedFields = $this->getDisplayedFieldsList();
		$inlineFieldTypes = $this->getInlineFieldTypes();

		$fieldCodes = array_keys($this->additionalSelect);
		$systemFieldHints = $this->getSystemFieldHints($fieldCodes);
		foreach ($fieldCodes as $code)
		{
			// The set of the tile may name a field the display does not hold - one closed to the reader, say.
			$displayedField = $displayedFields[$code] ?? null;
			if ($displayedField === null)
			{
				continue;
			}

			$fields[] = [
				'code' => $code,
				'title' => $this->sanitizeString($displayedField->getTitle()),
				'type' => $displayedField->getType(),
				'valueDelimiter' => in_array($displayedField->getType(), $inlineFieldTypes, true) ? ', ' : '<br>',
				'icon' => $displayedField->getDisplayParam('icon'),
				'html' => $displayedField->wasRenderedAsHtml(),
				'isMultiple' => $displayedField->isMultiple(),
				'helpMessage' => $displayedField->getUserFieldParams()['HELP_MESSAGE']
					?? $systemFieldHints[$code]
					?? '',
			];
		}

		return $fields;
	}

	/**
	 * The description of a system field for the hint of its title on a tile: field code => raw text. A
	 * field nobody described is absent, and an empty text is never put in its place - the tile keeps the
	 * value it carried before the release.
	 *
	 * Asked once per configuration of the board and never per tile (rule 6 of the decision): the texts
	 * belong to the set of fields of the entity type, and the tiles of a board share them.
	 *
	 * The tile is asked for by the codes the board speaks, and the service folds each of them to the
	 * field it belongs to (API-04), so a composite field of the card - the client, an amount together
	 * with its currency - shows the one text written for it on every column that represents it.
	 *
	 * **The text goes raw.** The tile writes it into `dataset.hint` without `hintHtml`, so the manager of
	 * the hints encodes it on show; a text encoded here would reach the reader as `&lt;b&gt;` (ALG-20).
	 *
	 * A board of every pipeline at once answers `-1` to {@see Entity::getCategoryId()}, which is the
	 * "pipeline is not known" of the setting: the descriptions of the level "all pipelines".
	 *
	 * @param list<string> $fieldCodes
	 * @return array<string, string>
	 */
	private function getSystemFieldHints(array $fieldCodes): array
	{
		$entityTypeId = $this->entity->getTypeId();
		if ($fieldCodes === [] || !EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$categoryId = $this->entity->getCategoryId();
		$descriptions = ServiceLocator::getInstance()->get(FieldDescriptionResolver::class)->getDescriptionsByNames(
			EntityType::fromId($entityTypeId),
			$categoryId < 0 ? null : $categoryId,
			$fieldCodes,
			Loc::getCurrentLang(),
		);

		$hints = [];
		foreach ($descriptions as $code => $description)
		{
			$hints[(string)$code] = $description->text;
		}

		return $hints;
	}

	private function getUsersData(?array $ids): array
	{
		if (empty($ids))
		{
			return [];
		}

		$users = [];
		$items = Container::getInstance()->getUserBroker()->getBunchByIds($ids);

		$prefix = $this->getEntity()->getGridId() ?? '';

		foreach ($items as $item)
		{
			$userId = $item['ID'];
			$title = $item['FORMATTED_NAME'] ?? null;
			$link = $item['SHOW_URL'] ?? null;
			$picture = $item['PHOTO_URL'] ?? null;

			$users[] = [
				'id' => $userId,
				'title' => htmlspecialcharsbx($title),
				'link' => htmlspecialcharsbx($link),
				'picture' => htmlspecialcharsbx($picture),
				'balloon' => \CCrmViewHelper::PrepareUserBaloonHtml([
					'PREFIX' => $prefix,
					'USER_ID' => $userId,
					'USER_NAME' => $title,
					'USER_PROFILE_URL' => $link,
					'ENCODE_USER_NAME' => true,
				]),
			];
		}

		return $users;
	}
}
