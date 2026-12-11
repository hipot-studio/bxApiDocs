<?php

namespace Bitrix\Crm\Component\EntityList\Grid\Row\Assembler\Field\AutomatedSolution;

use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router;
use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Buttons\Size;

final class TypesFieldAssembler extends FieldAssembler
{
	private const MAX_TYPES_IN_ROW = 10;

	private Router $router;

	public function __construct(array $columnIds, ?Settings $settings = null)
	{
		parent::__construct($columnIds, $settings);

		$this->router = Container::getInstance()->getRouter();
	}

	protected function prepareRow(array $row): array
	{
		if (empty($this->getColumnIds()))
		{
			return $row;
		}

		$row['columns'] ??= [];

		$content = $this->prepareContent(
			(int)($row['data']['ID'] ?? 0),
			(array)($row['data']['TYPE_IDS'] ?? []),
			(array)($row['data']['ADDITIONAL_TYPE_IDS'] ?? []),
		);

		foreach ($this->getColumnIds() as $columnId)
		{
			$row['columns'][$columnId] = $content;
		}

		return $row;
	}

	private function prepareContent(int $automatedSolutionId, array $primaryTypeIds, array $additionalTypeIds): string
	{
		$primaryTypeIds = $this->normalizeTypeIds($primaryTypeIds);
		$additionalTypeIds = array_values(array_diff($this->normalizeTypeIds($additionalTypeIds), $primaryTypeIds));

		$typeIds = array_merge($primaryTypeIds, $additionalTypeIds);
		$totalTypes = count($typeIds);
		$typesToRenderAsLinks = array_slice($typeIds, 0, self::MAX_TYPES_IN_ROW);

		$links = [];
		foreach ($typesToRenderAsLinks as $typeId)
		{
			$type = $this->getType($typeId);
			if (!$type)
			{
				continue;
			}

			$url = $this->router->getItemListUrlInCurrentView($type->getEntityTypeId());
			$isPrimary = in_array($typeId, $primaryTypeIds, true);

			$button = new Button([
				'text' => $type->getTitle(),
				'size' => Size::SMALL,
				'color' => Color::SECONDARY,
				'style' => $isPrimary ? AirButtonStyle::TINTED : AirButtonStyle::OUTLINE_NO_ACCENT,
				'air' => true,
				'link' => $url?->getUri(),
			]);

			$link = $button->render();
			if ($isPrimary)
			{
				$link .= $this->renderPrimaryMark();
			}

			$links[] = $link;
		}

		$content = implode(' ', $links);
		if (!empty($links))
		{
			$content = '<div class="crm-automated-solution-grid-types-container">' . $content . '</div>';
		}

		if (!empty($links))
		{
			$text = Loc::getMessage(
				'CRM_GRID_ROW_ASSEMBLER_AUTOMATED_SOLUTION_TYPES_SHOW_LIST',
				['#TOTAL_COUNT#' => $totalTypes],
			);

			$url = $this->router->getExternalTypeListUrl()->addParams([
				'AUTOMATED_SOLUTION' => $automatedSolutionId,
				'apply_filter' => 'Y',
			]);

			$button = new Button([
				'text' => $text,
				'size' => Size::SMALL,
				'color' => Color::LINK,
				'style' => AirButtonStyle::PLAIN,
				'air' => true,
				'link' => $url->getUri(),
				'classList' => ['crm-automated-solution-grid-types-show-list-button'],
			]);

			$content .= '<div>' . $button->render() . '</div>';
		}

		return $content;
	}

	/**
	 * @return int[] unique positive ids in ascending order
	 */
	private function normalizeTypeIds(array $typeIds): array
	{
		$typeIds = array_unique(array_filter(array_map('intval', $typeIds), static fn(int $id) => $id > 0));
		sort($typeIds);

		return $typeIds;
	}

	private function renderPrimaryMark(): string
	{
		$text = htmlspecialcharsbx(
			(string)Loc::getMessage('CRM_GRID_ROW_ASSEMBLER_AUTOMATED_SOLUTION_TYPES_PRIMARY'),
		);

		return '<visually-hidden>' . $text . '</visually-hidden>';
	}

	private function getType(int $id): ?Type
	{
		return Container::getInstance()->getType($id);
	}
}
