<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\Registry;
use Bitrix\Mobile\Internal\Service\Marketing\Rule\ManifestBannerRuleSet;

/**
 * Tells whether a manifest of the banners would work as a whole before it is put into the directory of the
 * manifests, naming every error found with the banner and the node it is in. A fault of the document is the one
 * error; otherwise every banner is checked by the checks of the catalog, each fault an error of its own, its code
 * against the other banners of the document and the other manifests, and the rule of a banner built against a
 * new registry of the provider, which nothing is registered in. The validator only reads: it writes no line and no
 * file and keeps nothing between calls.
 */
final class ManifestValidator
{
	public const ERROR_JSON = 'MARKETING_MANIFEST_MALFORMED_JSON';
	public const ERROR_DOCUMENT = 'MARKETING_MANIFEST_INVALID_DOCUMENT';
	public const ERROR_BANNER = 'MARKETING_MANIFEST_INVALID_BANNER';
	public const ERROR_DUPLICATE_CODE = 'MARKETING_MANIFEST_DUPLICATE_CODE';
	public const WARNING_UNREAD = 'MARKETING_MANIFEST_UNREAD';

	/** @var \Closure(): Registry */
	private readonly \Closure $registryProvider;
	private readonly ManifestDeclarationSource $declarations;
	private readonly BannerParser $parser;

	/**
	 * @param \Closure(): Registry $registryProvider a new registry for every call
	 * @param ManifestDeclarationSource|null $declarations the other manifests of the directory; those of the module
	 *     when not given
	 */
	public function __construct(
		\Closure $registryProvider,
		?ManifestDeclarationSource $declarations = null,
		?BannerParser $parser = null,
	)
	{
		$this->registryProvider = $registryProvider;
		$this->parser = $parser ?? new BannerParser();
		$this->declarations = $declarations ?? new ManifestDeclarationSource(null, null, $this->parser);
	}

	/**
	 * @param string|null $replacedPath the path, relative to the module, of the manifest the document replaces: its
	 *     declarations do not count and it gives no warning
	 * @return Result successful when nothing is wrong; its data holds the warnings under "warnings", always
	 */
	public function validate(string $json, ?string $replacedPath = null): Result
	{
		$result = new Result();
		$result->setData(['warnings' => []]);

		$document = ManifestDocumentCheck::check($json);
		if ($document->fault !== null)
		{
			return $result->addError(new Error(
				(string)$document->reason,
				$document->fault === ManifestDocument::FAULT_JSON ? self::ERROR_JSON : self::ERROR_DOCUMENT,
				self::errorData(null, null, $document->faultPath),
			));
		}

		$events = $this->readOtherManifests($replacedPath);
		$result->setData(['warnings' => self::warningsOf($events)]);
		$declaredBy = self::declaredBy($events);

		$checks = array_map(
			fn(mixed $node): ?BannerCheck => is_array($node) ? $this->parser->check($node) : null,
			$document->banners,
		);
		$firstOf = self::firstIndexOfEveryCode($checks);
		$errorsOf = [];
		$built = [];
		foreach ($document->banners as $index => $node)
		{
			$code = is_array($node) && is_string($node['code'] ?? null) ? $node['code'] : null;
			$check = $checks[$index];
			if ($check === null)
			{
				$errorsOf[$index] = [self::bannerError(ManifestDocumentCheck::notAnObject(), $index, null)];

				continue;
			}

			[$structureErrors, $banner] = $this->checkStructure($check, $index, $code, $replacedPath ?? '');
			$errorsOf[$index] = [
				...$structureErrors,
				...self::repeatErrors($check->code, $index, $code, $firstOf, $declaredBy),
			];
			if ($banner !== null)
			{
				$built[$index] = [$banner, $code];
			}
		}

		foreach ($this->checkSemantics($built) as $index => $errors)
		{
			$errorsOf[$index] = [...$errorsOf[$index], ...$errors];
		}

		foreach ($errorsOf as $errors)
		{
			$result->addErrors($errors);
		}

		return $result;
	}

	/**
	 * Every event of the other manifests, read once for the call; those of the replaced path are left out before
	 * anything else.
	 *
	 * @return list<ManifestFileEvent>
	 */
	private function readOtherManifests(?string $replacedPath): array
	{
		return array_values(array_filter(
			$this->declarations->read(),
			static fn(ManifestFileEvent $event): bool => $replacedPath === null || $event->path !== $replacedPath,
		));
	}

	/**
	 * @param list<ManifestFileEvent> $events
	 * @return list<Error> a warning for every manifest that cannot be read or is turned away whole
	 */
	private static function warningsOf(array $events): array
	{
		$warnings = [];
		foreach ($events as $event)
		{
			$unread = $event->state === ManifestFileEvent::STATE_UNREAD
				|| $event->state === ManifestFileEvent::STATE_REJECTED
			;
			if ($unread && is_string($event->path))
			{
				$warnings[] = new Error(
					'manifest ' . $event->path . ' is not read',
					self::WARNING_UNREAD,
					['manifest' => $event->path],
				);
			}
		}

		return $warnings;
	}

	/**
	 * @param list<ManifestFileEvent> $events
	 * @return array<string, list<string>> code => every manifest that declares it in an accepted banner, once each,
	 *     in the order of the paths
	 */
	private static function declaredBy(array $events): array
	{
		$declaredBy = [];
		foreach ($events as $event)
		{
			if (!is_string($event->path))
			{
				continue;
			}

			foreach ($event->accepted as $banner)
			{
				$paths = $declaredBy[$banner['code']] ?? [];
				if (!in_array($event->path, $paths, true))
				{
					$declaredBy[$banner['code']] = [...$paths, $event->path];
				}
			}
		}

		return $declaredBy;
	}

	/**
	 * @return array{0: list<Error>, 1: ?BannerDefinition} every fault of the structure of the banner or the refusal
	 *     of its build, and the banner when it is built
	 */
	private function checkStructure(BannerCheck $check, int $index, ?string $code, string $source): array
	{
		$errors = array_map(
			static fn(ManifestException $fault): Error => self::bannerError($fault, $index, $code),
			$check->faults,
		);
		if ($check->normalized === null)
		{
			return [$errors, null];
		}

		try
		{
			return [$errors, $this->parser->build($check->normalized, $source, $index)];
		}
		catch (ArgumentException $exception)
		{
			$errors[] = new Error($exception->getMessage(), self::ERROR_BANNER, self::errorData($index, $code, null));

			return [$errors, null];
		}
	}

	/**
	 * The rule of every banner built is checked fully by one new registry of the call, which registers nothing,
	 * so a banner repeated in the document is checked as the first one. The registry is not asked anything else.
	 *
	 * @param array<int, array{0: BannerDefinition, 1: ?string}> $built index => the banner and its code as written
	 * @return array<int, list<Error>> index => the errors of the registry, in its order
	 */
	private function checkSemantics(array $built): array
	{
		if ($built === [])
		{
			return [];
		}

		$registry = ($this->registryProvider)();
		$errorsOf = [];
		foreach ($built as $index => [$banner, $code])
		{
			$errorsOf[$index] = array_map(
				static fn(Error $error): Error => self::semanticError($error, $index, $code),
				array_values($registry->checkRuleFully(ManifestBannerRuleSet::ruleOf($banner))->getErrors()),
			);
		}

		return $errorsOf;
	}

	/**
	 * The error of the registry with its code and words, addressed to the banner; it keeps the fact it names and
	 * leaves the rule out.
	 */
	private static function semanticError(Error $error, int $index, ?string $code): Error
	{
		$data = $error->getCustomData();
		$fact = is_array($data) && array_key_exists('fact', $data) ? ['fact' => $data['fact']] : [];

		return new Error($error->getMessage(), $error->getCode(), [...self::errorData($index, $code, null), ...$fact]);
	}

	/**
	 * @param list<BannerCheck|null> $checks
	 * @return array<string, int> code => the index of the first banner of the document that takes it
	 */
	private static function firstIndexOfEveryCode(array $checks): array
	{
		$firstOf = [];
		foreach ($checks as $index => $check)
		{
			if ($check?->code !== null)
			{
				$firstOf[$check->code] ??= $index;
			}
		}

		return $firstOf;
	}

	/**
	 * A banner takes its code when the code is valid, whatever its other faults.
	 *
	 * @param array<string, int> $firstOf
	 * @param array<string, list<string>> $declaredBy
	 * @return list<Error> the repeat of the code in the document, then the one in the other manifests
	 */
	private static function repeatErrors(
		?string $takenCode,
		int $index,
		?string $code,
		array $firstOf,
		array $declaredBy,
	): array
	{
		if ($takenCode === null)
		{
			return [];
		}

		$errors = [];
		if ($firstOf[$takenCode] !== $index)
		{
			$errors[] = new Error(
				'code "' . $takenCode . '" is already declared by banner #' . $firstOf[$takenCode],
				self::ERROR_DUPLICATE_CODE,
				self::errorData($index, $code, 'code'),
			);
		}

		$manifests = $declaredBy[$takenCode] ?? [];
		if ($manifests !== [])
		{
			$errors[] = new Error(
				'code "' . $takenCode . '" is already declared by ' . implode(', ', $manifests),
				self::ERROR_DUPLICATE_CODE,
				[...self::errorData($index, $code, 'code'), 'manifests' => $manifests],
			);
		}

		return $errors;
	}

	private static function bannerError(ManifestException $fault, int $index, ?string $code): Error
	{
		return new Error(
			$fault->getMessage(),
			self::ERROR_BANNER,
			self::errorData($index, $code, $fault->getNodePath()),
		);
	}

	/**
	 * @return array{bannerIndex: ?int, bannerCode: ?string, path: ?string}
	 */
	private static function errorData(?int $index, ?string $code, ?string $path): array
	{
		return ['bannerIndex' => $index, 'bannerCode' => $code, 'path' => $path];
	}
}
