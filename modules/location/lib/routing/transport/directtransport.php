<?php

namespace Bitrix\Location\Routing\Transport;

use Bitrix\Location\Routing\TravelProfile;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

/**
 * Talks to OSRM (GET /table, /route) and VROOM (POST /) directly.
 */
class DirectTransport implements IRoutingTransport
{
	private const TABLE_BLOCK_SIDE = 100;
	private const TABLE_REQUEST_URL_BYTES = 8000;
	private const TABLE_DATA_KEYS = ['durations', 'distances'];
	public function __construct(
		private readonly string $osrmUrl,
		private readonly ?string $vroomUrl = null,
	)
	{
	}

	public function table(
		array $points,
		array $sources,
		array $destinations,
		int $deadlineSeconds,
		TravelProfile $profile = TravelProfile::Car,
	): TransportResponse
	{
		$client = $this->makeHttpClient($deadlineSeconds);
		$url = $this->tableUrl($points, $sources, $destinations, $profile);
		if (strlen($url) <= self::TABLE_REQUEST_URL_BYTES)
		{
			$response = $this->request($client, static fn (HttpClient $client) => $client->get($url));
			if (
				($response->getBody()['code'] ?? null) !== 'TooBig'
				|| max(count($sources), count($destinations)) <= self::TABLE_BLOCK_SIDE
			)
			{
				return $response;
			}
		}

		return $this->tableInBlocks($client, $points, $sources, $destinations, $profile);
	}

	/**
	 * @param list<array{float, float}> $points
	 * @param list<int> $sources
	 * @param list<int> $destinations
	 */
	private function tableUrl(array $points, array $sources, array $destinations, TravelProfile $profile): string

	{
		$allIndexes = array_keys($points);
		$query = [];
		if ($sources !== $allIndexes)
		{
			$query[] = 'sources=' . implode(';', $sources);
		}
		if ($destinations !== $allIndexes)
		{
			$query[] = 'destinations=' . implode(';', $destinations);
		}
		$query[] = 'annotations=duration,distance';

		return $this->makeOsrmUrl('table', $points, $profile) . '?' . implode('&', $query);
	}

	/**
	 * OSRM's default --max-table-size=100 limits the product of the two axes to 10,000 cells.
	 * A single client enforces the original deadline across all the blocks.
	 *
	 * @param list<array{float, float}> $points
	 * @param list<int> $sources
	 * @param list<int> $destinations
	 */
	private function tableInBlocks(
		HttpClient $client,
		array $points,
		array $sources,
		array $destinations,
		TravelProfile $profile,
	): TransportResponse
	{
		$sourceBlocks = array_chunk($sources, self::TABLE_BLOCK_SIDE);
		$destinationBlocks = array_chunk($destinations, self::TABLE_BLOCK_SIDE);
		$answer = ['code' => 'Ok', 'durations' => [], 'distances' => [], 'sources' => [], 'destinations' => []];
		$snapsByPoint = [];
		foreach ($sourceBlocks as $rowBlock => $sourceBlock)
		{
			foreach ($destinationBlocks as $columnBlock => $destinationBlock)
			{
				$url = $this->tableBlockUrl($points, $sourceBlock, $destinationBlock, $profile);
				if (strlen($url) > self::TABLE_REQUEST_URL_BYTES)
				{
					return new TransportResponse(400, ['code' => 'TooBig']);
				}

				$response = $this->request($client, static fn (HttpClient $client) => $client->get($url));
				$body = $response->getBody();
				if ($response->getStatus() !== 200 || $body === null || ($body['code'] ?? 'Ok') !== 'Ok')
				{
					return $response;
				}

				$sourceSnaps = $this->tableSnaps($body, 'sources', count($sourceBlock));
				$destinationSnaps = $this->tableSnaps($body, 'destinations', count($destinationBlock));
				if (
					!$this->rememberSnaps($snapsByPoint, $sourceBlock, $sourceSnaps)
					|| !$this->rememberSnaps($snapsByPoint, $destinationBlock, $destinationSnaps)
				)
				{
					return new TransportResponse(502, null);
				}

				$rowOffset = $rowBlock * self::TABLE_BLOCK_SIDE;
				if (!$this->mergeTableCells($answer, $body, $rowOffset, count($sourceBlock), count($destinationBlock)))
				{
					return new TransportResponse(502, null);
				}
				if ($columnBlock === 0)
				{
					array_push($answer['sources'], ...$sourceSnaps);
				}
				if ($rowBlock === 0)
				{
					array_push($answer['destinations'], ...$destinationSnaps);
				}
			}
		}

		return new TransportResponse(200, $answer);
	}

	/**
	 * @param list<array{float, float}> $points
	 * @param list<int> $sources
	 * @param list<int> $destinations
	 */
	private function tableBlockUrl(array $points, array $sources, array $destinations, TravelProfile $profile): string
	{
		// OSRM uses the whole list of coordinates to choose the road component before computing the requested cells.
		$url = $this->tableUrl($points, $sources, $destinations, $profile);
		if (strlen($url) <= self::TABLE_REQUEST_URL_BYTES)
		{
			return $url;
		}

		$indexes = array_values(array_unique([...$sources, ...$destinations]));
		if (count($indexes) === 1)
		{
			// The diagonal block with a single place still needs two coordinates in the OSRM URL.
			return $this->tableUrl(
				[$points[$indexes[0]], $points[$indexes[0]]],
				array_fill(0, count($sources), 0),
				array_fill(0, count($destinations), 1),
				$profile,
			);
		}

		$local = array_flip($indexes);

		return $this->tableUrl(
			array_map(static fn (int $index): array => $points[$index], $indexes),
			array_map(static fn (int $index): int => $local[$index], $sources),
			array_map(static fn (int $index): int => $local[$index], $destinations),
			$profile,
		);
	}

	private function mergeTableCells(array &$answer, array $block, int $rowOffset, int $rows, int $columns): bool
	{
		foreach (self::TABLE_DATA_KEYS as $key)
		{
			$matrix = $block[$key] ?? null;
			if (!is_array($matrix) || !array_is_list($matrix) || count($matrix) !== $rows)
			{
				return false;
			}
			foreach ($matrix as $i => $row)
			{
				if (!is_array($row) || !array_is_list($row) || count($row) !== $columns)
				{
					return false;
				}
				$answer[$key][$rowOffset + $i] = [...($answer[$key][$rowOffset + $i] ?? []), ...$row];
			}
		}

		return true;
	}

	private function tableSnaps(array $body, string $axis, int $count): array
	{
		$waypoints = $body[$axis] ?? [];

		return array_map(static fn (int $index): mixed => $waypoints[$index] ?? null, range(0, $count - 1));
	}

	private function rememberSnaps(array &$snapsByPoint, array $points, array $snaps): bool
	{
		foreach ($points as $offset => $point)
		{
			$snap = $snaps[$offset];
			if (array_key_exists($point, $snapsByPoint) && $snapsByPoint[$point] != $snap)
			{
				return false;
			}
			$snapsByPoint[$point] = $snap;
		}

		return true;
	}

	public function route(
		array $points,
		bool $geometry,
		int $deadlineSeconds,
		TravelProfile $profile = TravelProfile::Car,
	): TransportResponse
	{
		$url = $this->makeOsrmUrl('route', $points, $profile)
			. '?overview=' . ($geometry ? 'full' : 'false')
			. '&geometries=polyline6&steps=false'
			. ($geometry ? '&annotations=distance' : '')
		;

		return $this->send($deadlineSeconds, static fn(HttpClient $client) => $client->get($url));
	}

	public function optimize(array $vroomInput, int $deadlineSeconds): TransportResponse
	{
		if (!$this->canOptimize())
		{
			return new TransportResponse(0, null, TransportResponse::FAILURE_NETWORK);
		}

		$url = (string)$this->vroomUrl;
		$body = Json::encode($vroomInput, JSON_UNESCAPED_UNICODE);

		return $this->send(
			$deadlineSeconds,
			static function (HttpClient $client) use ($url, $body, $deadlineSeconds)
			{
				$client->setTimeout($deadlineSeconds);
				$client->setHeader('Content-Type', 'application/json');

				return $client->post($url, $body);
			},
		);
	}

	public function canOptimize(): bool
	{
		return $this->vroomUrl !== null && $this->vroomUrl !== '';
	}

	protected function makeHttpClient(int $deadlineSeconds): HttpClient
	{
		$connect = max(1, intdiv($deadlineSeconds, 3));

		return new RoutingHttpClient($deadlineSeconds, [
			'socketTimeout' => $connect,
			'streamTimeout' => max(1, $deadlineSeconds),
			'redirect' => false,
		]);
	}

	/**
	 * @param list<array{float, float}> $points Points as [lat, lon].
	 */
	private function makeOsrmUrl(string $service, array $points, TravelProfile $profile): string
	{
		$coordinates = [];
		foreach ($points as [$lat, $lon])
		{
			$coordinates[] = $this->formatNumber($lon) . ',' . $this->formatNumber($lat);
		}

		return rtrim($this->osrmUrl, '/') . '/' . $service . '/v1/' . $profile->value . '/' . implode(';', $coordinates);
	}

	private function formatNumber(float $value): string
	{
		$text = rtrim(sprintf('%.6F', $value), '0');

		return rtrim($text, '.');
	}

	/**
	 * @param callable(HttpClient): (string|bool) $request
	 */
	private function send(int $deadlineSeconds, callable $request): TransportResponse
	{
		return $this->request($this->makeHttpClient($deadlineSeconds), $request);
	}

	/** @param callable(HttpClient): (string|bool) $request */
	private function request(HttpClient $client, callable $request): TransportResponse
	{
		$client->setHeader('Accept', 'application/json');

		$answer = $request($client);
		if ($answer === false)
		{
			return new TransportResponse(0, null, $this->detectFailure($client));
		}

		$body = null;
		if (is_string($answer) && $answer !== '')
		{
			try
			{
				$decoded = Json::decode($answer);
				$body = is_array($decoded) ? $decoded : null;
			}
			catch (\Throwable)
			{
				$body = null;
			}
		}

		return new TransportResponse((int)$client->getStatus(), $body);
	}

	private function detectFailure(HttpClient $client): string
	{
		foreach ((array)$client->getError() as $message)
		{
			if (preg_match('/time(d)?[ -]?out/i', (string)$message))
			{
				return TransportResponse::FAILURE_TIMEOUT;
			}
		}

		return TransportResponse::FAILURE_NETWORK;
	}
}
