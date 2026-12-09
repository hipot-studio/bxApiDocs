<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Service\TemplateBlock\EffectiveValueResolver;
use Bitrix\Main\Result;
use Closure;

final class TemplateBlockValueService
{
	private readonly EffectiveValueResolver $resolver;

	/**
	 * @param Closure(array): (array|false|null)|null $resolveSource Trusted lookup by the native SourceType tuple.
	 * Return a descriptor for an accessible, in-scope source; false for an existing but forbidden/unavailable
	 * source or object. For activity tuples, null proves the object absent from the entire native evaluation
	 * context, including outside scope; a missing field on an existing object returns false.
	 * Lookup failures must throw or return false. This distinction is required for native [object, field] pairs.
	 * @param array $documentType Server-owned document context for native field types.
	 */
	public function __construct(?Closure $resolveSource = null, array $documentType = [])
	{
		$this->resolver = new EffectiveValueResolver($resolveSource, $documentType);
	}

	/**
	 * Resolves a block input without changing its carrier or materializing its default in InputValues.
	 *
	 * @param array $descriptor Native input descriptor, including optional ValueDefault or legacy Default.
	 * @param array $values Usage InputValues; key presence selects an explicit value.
	 * @param string $id Stable input ID.
	 * @param Closure(mixed): mixed|null $evaluate Runtime evaluation without implicit type conversion.
	 * Return literal computed data; throw on unresolved evaluation. Result content never signals a binding.
	 * @return Result Data: value, source (present/default/unset), isEmpty, isDynamic.
	 */
	public function resolve(array $descriptor, array $values, string $id, ?Closure $evaluate = null): Result
	{
		return $this->resolver->resolve($descriptor, $values, $id, $evaluate);
	}

	/**
	 * Converts a resolved bool or number text, e.g. 'true' or '1,5', to the value the property dialog stores.
	 * Typed values and other types are kept. Unevaluated bindings must not be passed: they are converted as literals.
	 *
	 * @param array $descriptor Native input descriptor.
	 * @param mixed $value Value of a successful resolution, evaluated when it was dynamic.
	 */
	public function normalize(array $descriptor, mixed $value): mixed
	{
		return $this->resolver->normalize($value, $descriptor);
	}

	/**
	 * Document field descriptor a Document:<id> reference reads: by its key or, as the engine reads it,
	 * by the Alias a field declares.
	 *
	 * @param array $fields Fields of the document type.
	 * @param string $id Field of the reference.
	 */
	public static function findDocumentField(array $fields, string $id): array|false
	{
		if (is_array($fields[$id] ?? null))
		{
			return $fields[$id];
		}
		$key = \CBPDocument::getDocumentFieldsAliasesMap($fields)[$id] ?? null;

		return $key !== null && is_array($fields[$key] ?? null) ? $fields[$key] : false;
	}
}
