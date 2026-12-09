<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template\Fragment\Stock;

use Bitrix\Bizproc\Internal\Service\Template\NodeMessageResolver;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Entity\Template\NodesInstaller;
use Bitrix\Bizproc\Runtime\ActivitySearcher\Searcher;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Fragment\FragmentCodec;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\IO;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Localization\Translation;
use Bitrix\Main\Web\Json;

/**
 * The stock fragments the module ships: one package per directory, `<code>/fragment.json` plus
 * `<code>/lang/<language>/fragment.json.php`. The set is whatever the module carries now - the packages are
 * read on request and nothing of them is kept anywhere else, so a new version of the module changes the set
 * by the very act of being installed.
 *
 * A package is checked by the rules of a saved fragment ({@see FragmentCodec::fromArray()}) and by the rules
 * of its own declarations. A package that fails any of them is left out silently: a broken package must not
 * take the library down with it.
 *
 * Visibility is the question whether the portal has every node of a package at all - on any depth, and not
 * excluded on it as a whole. Being deprecated is asked of the top level only, the way the applicability filter
 * asks it ({@see \Bitrix\Bizproc\Workflow\Template\Fragment\ApplicabilityFilter}): the inner action of a
 * complex node may be deprecated as a node of its own while the complex node is the supported way to use it.
 * Neither the document type nor the tariff is asked - those are questions of the insertion, and the list is
 * the same for every scheme.
 */
final class StockFragmentCatalog
{
	public const CODE_PATTERN = '/^[a-z][a-z0-9_]{2,63}$/';
	public const COPY_TOKEN_PLACEHOLDER = '%COPY_TOKEN%';
	public const LANGUAGES = ['ru', 'en', 'de', 'kz'];
	public const FALLBACK_LANGUAGE = 'en';

	public const HINT_BOT_NOT_CONFIGURED = 'bot_not_configured';
	public const HINT_KNOWLEDGE_BASE_NOT_SELECTED = 'knowledge_base_not_selected';

	public const WHEN_PROPERTY_EMPTY = 'property_empty';
	public const WHEN_SCHEME_LACKS_NODE = 'scheme_lacks_node';

	private const DEFAULT_DIRECTORY = '/bitrix/modules/bizproc/fragments';
	private const PACKAGE_FILE_NAME = 'fragment.json';
	private const MESSAGES_FILE_NAME = 'fragment.json.php';
	private const SEARCHER_SERVICE = 'bizproc.runtime.activitysearcher.searcher';

	private const KEY_FORMAT = 'FORMAT';
	private const KEY_SORT = 'SORT';
	private const KEY_NAME = 'NAME';
	private const KEY_DESCRIPTION = 'DESCRIPTION';
	private const KEY_NODES = 'NODES';
	private const KEY_LINKS = 'LINKS';
	private const KEY_REVIEW = 'REVIEW';

	private const REVIEW_NODE = 'NODE';
	private const REVIEW_HINT = 'HINT';
	private const REVIEW_WHEN = 'WHEN';
	private const REVIEW_PROPERTY = 'PROPERTY';
	private const REVIEW_NODE_TYPE = 'NODE_TYPE';

	private const DEFAULT_SORT = 100;

	private const HINTS = [self::HINT_BOT_NOT_CONFIGURED, self::HINT_KNOWLEDGE_BASE_NOT_SELECTED];

	/** what the condition of a declaration needs besides the node it names */
	private const WHEN_REQUIRES = [
		self::WHEN_PROPERTY_EMPTY => self::REVIEW_PROPERTY,
		self::WHEN_SCHEME_LACKS_NODE => self::REVIEW_NODE_TYPE,
	];

	private readonly string $directory;
	private ?Searcher $searcher;

	/**
	 * @var array<string, array{known: bool, deprecated: bool}> the verdict of the catalog of the activities,
	 *      by the type of the node
	 */
	private array $types = [];

	public function __construct(?string $directory = null, ?Searcher $searcher = null)
	{
		$this->directory = rtrim($directory ?? Application::getDocumentRoot() . self::DEFAULT_DIRECTORY, '/');
		$this->searcher = $searcher;
	}

	/**
	 * @return list<StockFragment> by the sort of a package, then by its code
	 */
	public function listVisible(string $languageId): array
	{
		$fragments = [];

		foreach ($this->codes() as $code)
		{
			$package = $this->readPackage($code);
			if ($package !== null && $this->isVisible($package[self::KEY_NODES]))
			{
				$fragments[] = $this->toFragment($code, $package, $languageId);
			}
		}

		usort(
			$fragments,
			static fn(StockFragment $left, StockFragment $right): int => [$left->sort, $left->code]
				<=> [$right->sort, $right->code],
		);

		return $fragments;
	}

	/**
	 * A package by its code, visible or not: whether it may be inserted is the question of the filters of the
	 * insertion. A code that is no code of a package is answered before a single file is touched.
	 */
	public function find(string $code, string $languageId): ?StockFragment
	{
		if (!preg_match(self::CODE_PATTERN, $code))
		{
			return null;
		}

		$package = $this->readPackage($code);

		return $package === null ? null : $this->toFragment($code, $package, $languageId);
	}

	/**
	 * @return list<string>
	 */
	private function codes(): array
	{
		if (!IO\Directory::isDirectoryExists($this->directory))
		{
			return [];
		}

		$entries = scandir($this->directory);
		if ($entries === false)
		{
			return [];
		}

		return array_values(array_filter(
			$entries,
			fn(string $entry): bool => preg_match(self::CODE_PATTERN, $entry) === 1
				&& IO\Directory::isDirectoryExists($this->directory . '/' . $entry),
		));
	}

	/**
	 * The package as it is written, checked and not yet translated; null for a package that fails a check.
	 */
	private function readPackage(string $code): ?array
	{
		$file = $this->packageDirectory($code) . '/' . self::PACKAGE_FILE_NAME;
		if (!IO\File::isFileExists($file))
		{
			return null;
		}

		try
		{
			$package = Json::decode((string)IO\File::getFileContents($file));
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!is_array($package))
		{
			return null;
		}

		$envelope = FragmentCodec::fromArray([
			self::KEY_FORMAT => $package[self::KEY_FORMAT] ?? null,
			'DOCUMENT_TYPE' => Workflow::getComplexType(),
			self::KEY_NODES => $package[self::KEY_NODES] ?? null,
			self::KEY_LINKS => $package[self::KEY_LINKS] ?? null,
		]);
		if (!$envelope->isSuccess())
		{
			return null;
		}

		$sort = $package[self::KEY_SORT] ?? self::DEFAULT_SORT;
		$name = $package[self::KEY_NAME] ?? null;
		$description = $package[self::KEY_DESCRIPTION] ?? '';
		$review = $package[self::KEY_REVIEW] ?? [];

		if (
			!is_int($sort)
			|| !is_string($name)
			|| $name === ''
			|| !is_string($description)
			|| !is_array($review)
			|| !$this->isReviewOf($review, $envelope->getData()['nodes'])
		)
		{
			return null;
		}

		return [
			self::KEY_SORT => $sort,
			self::KEY_NAME => $name,
			self::KEY_DESCRIPTION => $description,
			self::KEY_NODES => $envelope->getData()['nodes'],
			self::KEY_LINKS => $envelope->getData()['links'],
			self::KEY_REVIEW => array_values($review),
		];
	}

	/**
	 * Every declaration names a node of the top level of the package, a known hint and a known condition with
	 * what the condition needs: a declaration that could never be answered is a broken package, not a silent
	 * gap in the review.
	 */
	private function isReviewOf(array $review, array $nodes): bool
	{
		$names = [];
		foreach ($nodes as $node)
		{
			$name = is_array($node) ? ($node[NodesToTemplate::ELEMENT_NAME] ?? null) : null;
			if (is_string($name) && $name !== '')
			{
				$names[$name] = true;
			}
		}

		foreach ($review as $declaration)
		{
			if (!is_array($declaration))
			{
				return false;
			}

			$node = $declaration[self::REVIEW_NODE] ?? null;
			$hint = $declaration[self::REVIEW_HINT] ?? null;
			$when = $declaration[self::REVIEW_WHEN] ?? null;

			if (
				!is_string($node)
				|| !isset($names[$node])
				|| !in_array($hint, self::HINTS, true)
				|| !is_string($when)
				|| !isset(self::WHEN_REQUIRES[$when])
			)
			{
				return false;
			}

			$required = $declaration[self::WHEN_REQUIRES[$when]] ?? null;
			if (!is_string($required) || $required === '')
			{
				return false;
			}
		}

		return true;
	}

	private function isVisible(array $nodes, bool $isTopLevel = true): bool
	{
		foreach ($nodes as $node)
		{
			$type = is_array($node) ? ($node[NodesToTemplate::ELEMENT_TYPE] ?? null) : null;
			if (!is_string($type) || $type === '')
			{
				return false;
			}

			$verdict = $this->typeVerdict($type);
			if (!$verdict['known'] || ($isTopLevel && $verdict['deprecated']))
			{
				return false;
			}

			$children = $node[NodesToTemplate::ELEMENT_CHILDREN] ?? [];
			if (is_array($children) && $children !== [] && !$this->isVisible($children, false))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{known: bool, deprecated: bool}
	 */
	private function typeVerdict(string $type): array
	{
		if (isset($this->types[$type]))
		{
			return $this->types[$type];
		}

		$description = $this->searcher()->searchByCode($type);

		return $this->types[$type] = [
			'known' => $description !== null && !$description->getExcluded(),
			'deprecated' => $description !== null && $description->getDeprecated(),
		];
	}

	private function toFragment(string $code, array $package, string $languageId): StockFragment
	{
		$translated = (new NodeMessageResolver())->resolve(
			[
				self::KEY_NAME => $package[self::KEY_NAME],
				self::KEY_DESCRIPTION => $package[self::KEY_DESCRIPTION],
				self::KEY_NODES => $package[self::KEY_NODES],
			],
			$this->messages($code, $languageId),
			new NodesInstaller(),
		);

		return new StockFragment(
			code: $code,
			name: $translated[self::KEY_NAME],
			description: $translated[self::KEY_DESCRIPTION],
			sort: $package[self::KEY_SORT],
			nodes: $translated[self::KEY_NODES],
			links: $package[self::KEY_LINKS],
			review: $package[self::KEY_REVIEW],
		);
	}

	/**
	 * The phrases of a package in the language of the reader. A language outside the set, and a language the
	 * package has no file for, give the fallback one.
	 *
	 * @return array<string, string>
	 */
	private function messages(string $code, string $languageId): array
	{
		$directory = $this->packageDirectory($code);

		$language = in_array($languageId, self::LANGUAGES, true) ? $languageId : self::FALLBACK_LANGUAGE;
		if (!$this->hasMessages($directory, $language))
		{
			$language = self::FALLBACK_LANGUAGE;
		}

		$messages = Loc::loadLanguageFile($directory . '/' . self::MESSAGES_FILE_NAME, $language);

		return is_array($messages) ? $messages : [];
	}

	private function hasMessages(string $directory, string $language): bool
	{
		$file = $directory . '/lang/' . $language . '/' . self::MESSAGES_FILE_NAME;

		return IO\File::isFileExists(Translation::convertLangPath($file, $language));
	}

	private function packageDirectory(string $code): string
	{
		return $this->directory . '/' . $code;
	}

	private function searcher(): Searcher
	{
		return $this->searcher ??= ServiceLocator::getInstance()->get(self::SEARCHER_SERVICE);
	}
}
