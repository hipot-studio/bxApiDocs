<?php

namespace Bitrix\Location\Routing;

final class PolylineCodec
{
	/**
	 * @return list<array{float, float}> Points as [lat, lon].
	 */
	public static function decode(string $text, int $precision): array
	{
		$factor = 10 ** $precision;
		$length = strlen($text);
		$index = 0;
		$lat = 0;
		$lon = 0;
		$points = [];

		while ($index < $length)
		{
			$lat += self::readValue($text, $index, $length);
			$lon += self::readValue($text, $index, $length);
			$points[] = [$lat / $factor, $lon / $factor];
		}

		return $points;
	}

	/**
	 * @param list<array{float, float}> $points Points as [lat, lon].
	 */
	public static function encode(array $points, int $precision): string
	{
		$factor = 10 ** $precision;
		$result = '';
		$prevLat = 0;
		$prevLon = 0;

		foreach ($points as [$lat, $lon])
		{
			$latInt = (int)round($lat * $factor);
			$lonInt = (int)round($lon * $factor);
			$result .= self::writeValue($latInt - $prevLat) . self::writeValue($lonInt - $prevLon);
			$prevLat = $latInt;
			$prevLon = $lonInt;
		}

		return $result;
	}

	private static function readValue(string $text, int &$index, int $length): int
	{
		$result = 0;
		$shift = 0;

		do
		{
			if ($index >= $length)
			{
				throw new \InvalidArgumentException('Truncated polyline');
			}

			$byte = ord($text[$index++]) - 63;
			$result |= ($byte & 0x1f) << $shift;
			$shift += 5;
		}
		while ($byte >= 0x20);

		return ($result & 1) ? ~($result >> 1) : ($result >> 1);
	}

	private static function writeValue(int $value): string
	{
		$value = $value < 0 ? ~($value << 1) : ($value << 1);
		$chunk = '';

		while ($value >= 0x20)
		{
			$chunk .= chr((0x20 | ($value & 0x1f)) + 63);
			$value >>= 5;
		}

		return $chunk . chr($value + 63);
	}
}
