<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest;

/**
 * How many rows one request of the layer may carry.
 *
 * One threshold answers every question of the contract about the size of a set: how many trade offers a
 * listing gives out at once, how many rows a currency conversion accepts on the way in, and how many ids
 * a listing may be narrowed down to. The answers to an excess differ - the listing is truncated, the
 * conversion and the set of ids are refused - but the size itself is the same, so a caller has one
 * number to hold rather than three.
 */
final class ProductBatchLimits
{
	public const MAX_ITEMS = 300;
}
