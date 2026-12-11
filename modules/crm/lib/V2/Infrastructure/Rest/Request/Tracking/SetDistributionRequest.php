<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\PoolItemDto;
use Bitrix\Main\Validation\Rule\InArray;
use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * `crm.tracking.distribution.set`: the kind of the values and the sources to give them to,
 * `items: [{sourceId, values}]`. Several sources are written by one request, so a value moves from one source to
 * another at once; the items are checked by the distribution itself, after the rights and the tariff.
 *
 * A kind out of {@see PoolItemDto::TYPES} is refused when the request is built, before the action asks the rights.
 *
 * `select` is there for the framework rather than for the client, as in
 * {@see \Bitrix\Crm\V2\Infrastructure\Rest\Request\Form\GetEmbeddingRequest}: the framework reads it from the
 * request of an answer that can carry relations, as a list does. Hidden, it stays out of the published contract;
 * the answer is the passed sources whole.
 */
final class SetDistributionRequest extends Request
{
	#[InArray(PoolItemDto::TYPES, strict: true, showValues: true)]
	public string $type;

	public array $items;

	#[Hidden]
	public ?SelectStructure $select = null;
}
