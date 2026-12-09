<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template\Fragment\Stock;

use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Fragment\Enum\SkipReason;
use Bitrix\Bizproc\Workflow\Template\Fragment\FragmentGraph;

/**
 * The steps of the preparation of an insertion only a stock fragment takes. A fragment of the library takes
 * none of them: its author answers for what it carries, while a stock fragment is written once for every
 * portal and has to fit the one it lands on.
 *
 * Every step is stateless and answers by what it is handed alone.
 */
final class StockFragmentPreparation
{
	/** The keys of the fields of the wizard the stock fragments declare; no shipped template uses them. */
	public const STOCK_CONSTANT_KEYS = [
		'SetupTemplateActivity_StkBotName',
		'SetupTemplateActivity_StkBotAvtr',
		'SetupTemplateActivity_StkBotUser',
	];

	/**
	 * The source of a constant declared by a wizard, as the editor writes it
	 * ({@see bizproc/install/js/bizproc/setup-template-activity/src/constants.js}).
	 */
	private const WIZARD_SOURCE = 'SetupTemplateActivity';
	private const WIZARD_TYPE = 'setuptemplateactivity';
	private const WIZARD_BLOCKS = 'blocks';
	private const ITEM_TYPE_CONSTANT = 'constant';

	private const CONSTANT_OBJECT = 'constant';

	private const AUX_PORT_PATTERN = '/^a\d+$/';
	private const TOOL_PORT_PATTERN = '/^t\d+$/';

	/**
	 * A tool of a complex node - a node every link of which goes from the auxiliary port of a complex node
	 * into its own tool port - is left out while the connections of the complex nodes are off. The link of
	 * such a port is drawn whatever the rollout says
	 * ({@see \Bitrix\Bizproc\Workflow\Template\Converter\TemplateToNodes}), so without this step the tool
	 * would land on a canvas that has no way to attach it.
	 *
	 * A node with no links at all is no tool: nothing says what it would be attached to.
	 *
	 * @return array{nodes: array, links: array, skipped: list<array{nodeName: string, reason: SkipReason}>}
	 */
	public static function skipToolsWithoutConnections(
		array $nodes,
		array $links,
		bool $complexNodeConnectionsAvailable,
	): array
	{
		if ($complexNodeConnectionsAvailable)
		{
			return ['nodes' => $nodes, 'links' => $links, 'skipped' => []];
		}

		$tools = self::toolNames($links);
		$kept = [];
		$skipped = [];

		foreach ($nodes as $node)
		{
			$name = is_array($node) ? (string)($node[NodesToTemplate::ELEMENT_NAME] ?? '') : '';
			if ($name !== '' && isset($tools[$name]))
			{
				$skipped[] = ['nodeName' => $name, 'reason' => SkipReason::Unsupported];

				continue;
			}

			$kept[] = $node;
		}

		return [
			'nodes' => $kept,
			'links' => $skipped === [] ? $links : FragmentGraph::keepLinksBetween($links, $kept),
			'skipped' => $skipped,
		];
	}

	/**
	 * The references to the fields the wizard of this very copy declares are no place to review: the fragment
	 * brings the declarations of those fields itself ({@see self::wizardConstants()}). A fragment without a
	 * wizard - or one whose wizard was left out - brings nothing, and its references to the fields of the
	 * stock wizards stay in the list: the process may not have those fields at all.
	 *
	 * @param list<array{nodeName: string, property: string, reference: string}> $unresolved
	 * @param list<string> $declaredKeys the keys of the fields the wizards of the copy declare
	 *
	 * @return list<array{nodeName: string, property: string, reference: string}>
	 */
	public static function dropStockConstantReferences(array $unresolved, array $declaredKeys): array
	{
		return array_values(array_filter(
			$unresolved,
			static fn(array $entry): bool => !self::isDeclaredStockConstantReference(
				(string)($entry['reference'] ?? ''),
				$declaredKeys,
			),
		));
	}

	/**
	 * The fields the wizards of the top level declare, in the form the editor writes the constants of a
	 * template in (`convertConstants` of `bizproc/install/js/bizproc/setup-template-activity/src/utils.js`).
	 * The obligation of a field is held by the wizard, so `Required` is 0 here, as it is there.
	 *
	 * @return array<string, array{Name: string, Description: string, Type: string, Required: int,
	 *     Multiple: int, Options: array|null, Default: mixed, Settings: mixed, Source: string}>
	 */
	public static function wizardConstants(array $nodes): array
	{
		$constants = [];

		foreach ($nodes as $node)
		{
			if (!is_array($node) || !self::isWizard($node))
			{
				continue;
			}

			$blocks = $node[NodesToTemplate::ELEMENT_PROPERTIES][self::WIZARD_BLOCKS] ?? null;
			foreach (is_array($blocks) ? $blocks : [] as $block)
			{
				$items = is_array($block) ? ($block['items'] ?? null) : null;
				foreach (is_array($items) ? $items : [] as $item)
				{
					if (
						is_array($item)
						&& ($item['itemType'] ?? null) === self::ITEM_TYPE_CONSTANT
						&& is_string($item['id'] ?? null)
						&& $item['id'] !== ''
					)
					{
						$constants[$item['id']] = self::convertConstant($item);
					}
				}
			}
		}

		return $constants;
	}

	/**
	 * The places to review the package declares, under the names the nodes now carry. Only the nodes that
	 * stayed are asked about: a declaration of a node left out has no new name, and the node itself is in the
	 * list of the skipped.
	 *
	 * A property declared to be filled by hand is a place to review while it is empty; a node the scheme has
	 * to have is a condition the editor checks, because only the editor sees the scheme after the insertion.
	 *
	 * @param list<array> $declared the review of the package ({@see StockFragment::$review})
	 * @param array<string, string> $renamed the new name of every node of the top level, by its old one
	 * @param array $nodes the nodes under their new names
	 *
	 * @return array{
	 *     needsReview: list<array{nodeName: string, references: list<string>, hint: string}>,
	 *     reviewIfMissing: list<array{nodeName: string, nodeType: string, hint: string}>
	 * }
	 */
	public static function review(array $declared, array $renamed, array $nodes): array
	{
		$byName = [];
		foreach ($nodes as $node)
		{
			$name = is_array($node) ? (string)($node[NodesToTemplate::ELEMENT_NAME] ?? '') : '';
			if ($name !== '')
			{
				$byName[$name] = $node;
			}
		}

		$needsReview = [];
		$reviewIfMissing = [];

		foreach ($declared as $declaration)
		{
			$newName = $renamed[(string)($declaration['NODE'] ?? '')] ?? null;
			if (!is_string($newName) || !isset($byName[$newName]))
			{
				continue;
			}

			$hint = (string)($declaration['HINT'] ?? '');

			switch ($declaration['WHEN'] ?? null)
			{
				case StockFragmentCatalog::WHEN_PROPERTY_EMPTY:
					$properties = $byName[$newName][NodesToTemplate::ELEMENT_PROPERTIES] ?? [];
					$property = (string)($declaration['PROPERTY'] ?? '');
					if (self::isEmpty(is_array($properties) ? ($properties[$property] ?? null) : null))
					{
						$needsReview[] = ['nodeName' => $newName, 'references' => [], 'hint' => $hint];
					}
					break;

				case StockFragmentCatalog::WHEN_SCHEME_LACKS_NODE:
					$reviewIfMissing[] = [
						'nodeName' => $newName,
						'nodeType' => (string)($declaration['NODE_TYPE'] ?? ''),
						'hint' => $hint,
					];
					break;
			}
		}

		return ['needsReview' => $needsReview, 'reviewIfMissing' => $reviewIfMissing];
	}

	/**
	 * @return array<string, true> the names of the nodes every link of which is a tool link into them
	 */
	private static function toolNames(array $links): array
	{
		$toolLinks = [];
		$otherLinks = [];

		foreach ($links as $link)
		{
			if (!is_array($link))
			{
				continue;
			}

			[$sourceName, $sourcePort] = self::splitEnd($link[0] ?? null);
			[$targetName, $targetPort] = self::splitEnd($link[1] ?? null);

			if (
				preg_match(self::AUX_PORT_PATTERN, $sourcePort) === 1
				&& preg_match(self::TOOL_PORT_PATTERN, $targetPort) === 1
			)
			{
				$toolLinks[$targetName] = true;
				$otherLinks[$sourceName] = true;

				continue;
			}

			$otherLinks[$sourceName] = true;
			$otherLinks[$targetName] = true;
		}

		return array_diff_key($toolLinks, $otherLinks);
	}

	/**
	 * @return array{string, string} the name of the node and its port
	 */
	private static function splitEnd(mixed $end): array
	{
		$parts = explode(NodesToTemplate::LINK_DELIMITER, is_scalar($end) ? (string)$end : '', 2);

		return [$parts[0], $parts[1] ?? ''];
	}

	private static function isDeclaredStockConstantReference(string $reference, array $declaredKeys): bool
	{
		if (preg_match(\CBPActivity::ValuePattern, $reference, $match) !== 1)
		{
			return false;
		}

		return mb_strtolower($match['object']) === self::CONSTANT_OBJECT
			&& in_array($match['field'], self::STOCK_CONSTANT_KEYS, true)
			&& in_array($match['field'], $declaredKeys, true)
		;
	}

	private static function isWizard(array $node): bool
	{
		$type = mb_strtolower((string)($node[NodesToTemplate::ELEMENT_TYPE] ?? ''));

		return $type === self::WIZARD_TYPE || $type === 'cbp' . self::WIZARD_TYPE;
	}

	private static function convertConstant(array $item): array
	{
		return [
			'Name' => (string)($item['name'] ?? ''),
			'Description' => (string)($item['description'] ?? ''),
			'Type' => (string)($item['constantType'] ?? ''),
			'Required' => 0,
			'Multiple' => empty($item['multiple']) ? 0 : 1,
			'Options' => is_array($item['options'] ?? null) ? $item['options'] : null,
			'Default' => $item['default'] ?? null,
			'Settings' => $item['settings'] ?? null,
			'Source' => self::WIZARD_SOURCE,
		];
	}

	private static function isEmpty(mixed $value): bool
	{
		if (is_array($value))
		{
			foreach ($value as $item)
			{
				if (!self::isEmpty($item))
				{
					return false;
				}
			}

			return true;
		}

		return $value === null || (is_string($value) && trim($value) === '');
	}
}
