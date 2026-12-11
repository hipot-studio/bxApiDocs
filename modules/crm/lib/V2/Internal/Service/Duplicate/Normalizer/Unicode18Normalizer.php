<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Normalizer;

use Bitrix\Crm\V2\Internal\Service\Duplicate\Normalizer\Data\Unicode18;

final class Unicode18Normalizer
{
	private const MAX_TOKEN_LENGTH = 3;
	private const HANGUL_FIRST = 0xAC00;
	private const HANGUL_LAST = 0xD7A3;
	private const HANGUL_LEADING = 0x1100;
	private const HANGUL_VOWEL = 0x1161;
	private const HANGUL_TRAILING = 0x11A7;
	private const HANGUL_VOWEL_COUNT = 21;
	private const HANGUL_TRAILING_COUNT = 28;

	public static function normalize(string $value): string
	{
		$points = [];
		foreach (mb_str_split(trim($value), 1, 'UTF-8') as $scalar)
		{
			$point = mb_ord($scalar, 'UTF-8');
			$replacement = Unicode18::COMPATIBILITY[$point] ?? $scalar;
			foreach (mb_str_split($replacement, 1, 'UTF-8') as $replacementScalar)
			{
				$points[] = mb_ord($replacementScalar, 'UTF-8');
			}
		}
		$points = self::toLowercase($points);
		$prepared = '';
		foreach ($points as $index => $point)
		{
			if ($point === 0x2F || $point === 0x2044)
			{
				$prepared .= self::isAsciiDigit($points[$index - 1] ?? -1)
					&& self::isAsciiDigit($points[$index + 1] ?? -1) ? '/' : ' ';
			}
			elseif ($point === 0x20 || ($point >= 0x09 && $point <= 0x0D)
				|| self::contains(Unicode18::LETTER_NUMBER_MARK, $point))
			{
				$prepared .= mb_chr($point === 0x451 ? 0x435 : $point, 'UTF-8');
			}
			else
			{
				$prepared .= ' ';
			}
		}
		$prepared = trim(preg_replace('/[\x09-\x0D ]+/', ' ', $prepared));
		$scalars = mb_str_split(self::toNfd($prepared), 1, 'UTF-8');
		$result = [];
		for ($index = 0, $length = count($scalars); $index < $length;)
		{
			$overlap = self::findOverlap($result, $scalars, $index);
			if ($overlap !== null)
			{
				[$outputLength, $inputLength, $output] = $overlap;
				for ($offset = 0; $offset < $outputLength; ++$offset)
				{
					array_pop($result);
				}
				array_push($result, ...mb_str_split($output, 1, 'UTF-8'));
				$index += $inputLength;

				continue;
			}
			$token = '';
			$output = $scalars[$index];
			$consumed = 1;
			for ($offset = 0; $offset < self::MAX_TOKEN_LENGTH && $index + $offset < $length; ++$offset)
			{
				if ($scalars[$index + $offset] === ' ')
				{
					break;
				}
				$token .= $scalars[$index + $offset];
				if (isset(Unicode18::TOKENS[$token]))
				{
					$output = Unicode18::TOKENS[$token];
					$consumed = $offset + 1;
				}
			}
			array_push($result, ...mb_str_split($output, 1, 'UTF-8'));
			$index += $consumed;
		}

		return implode('', $result);
	}

	private static function findOverlap(array $output, array $input, int $index): ?array
	{
		for ($outputLength = min(self::MAX_TOKEN_LENGTH - 1, count($output)); $outputLength > 0; --$outputLength)
		{
			$suffix = array_slice($output, -$outputLength);
			if (in_array(' ', $suffix, true))
			{
				continue;
			}
			$token = implode('', $suffix);
			$match = null;
			for ($offset = 0; $offset < self::MAX_TOKEN_LENGTH - $outputLength; ++$offset)
			{
				$scalar = $input[$index + $offset] ?? ' ';
				if ($scalar === ' ')
				{
					break;
				}
				$token .= $scalar;
				if (isset(Unicode18::TOKENS[$token]))
				{
					$match = [$outputLength, $offset + 1, Unicode18::TOKENS[$token]];
				}
			}
			if ($match !== null)
			{
				return $match;
			}
		}

		return null;
	}

	public static function toNfd(string $value): string
	{
		$points = [];
		foreach (mb_str_split($value, 1, 'UTF-8') as $scalar)
		{
			array_push($points, ...self::decompose(mb_ord($scalar, 'UTF-8')));
		}
		$result = '';
		$marks = [];
		foreach ($points as $point)
		{
			$class = Unicode18::COMBINING_CLASS[$point] ?? 0;
			if ($class === 0)
			{
				$result .= self::orderedMarks($marks) . mb_chr($point, 'UTF-8');
				$marks = [];
			}
			else
			{
				$marks[$class][] = mb_chr($point, 'UTF-8');
			}
		}

		return $result . self::orderedMarks($marks);
	}

	private static function orderedMarks(array $marks): string
	{
		ksort($marks, SORT_NUMERIC);
		$result = '';
		foreach ($marks as $classMarks)
		{
			$result .= implode('', $classMarks);
		}

		return $result;
	}

	private static function decompose(int $point): array
	{
		if ($point >= self::HANGUL_FIRST && $point <= self::HANGUL_LAST)
		{
			$index = $point - self::HANGUL_FIRST;
			$blockLength = self::HANGUL_VOWEL_COUNT * self::HANGUL_TRAILING_COUNT;
			$result = [
				self::HANGUL_LEADING + intdiv($index, $blockLength),
				self::HANGUL_VOWEL + intdiv($index % $blockLength, self::HANGUL_TRAILING_COUNT),
			];
			if ($index % self::HANGUL_TRAILING_COUNT !== 0)
			{
				$result[] = self::HANGUL_TRAILING + $index % self::HANGUL_TRAILING_COUNT;
			}

			return $result;
		}
		if (!isset(Unicode18::DECOMPOSITION[$point]))
		{
			return [$point];
		}
		$result = [];
		foreach (Unicode18::DECOMPOSITION[$point] as $child)
		{
			array_push($result, ...self::decompose($child));
		}

		return $result;
	}

	private static function toLowercase(array $points): array
	{
		$followingCased = [];
		$cased = false;
		for ($index = count($points) - 1; $index >= 0; --$index)
		{
			$followingCased[$index] = $cased;
			if (!self::contains(Unicode18::CASE_IGNORABLE, $points[$index]))
			{
				$cased = self::contains(Unicode18::CASED, $points[$index]);
			}
		}
		$result = [];
		$precedingCased = false;
		foreach ($points as $index => $point)
		{
			if ($point === 0x3A3)
			{
				$result[] = $precedingCased && !$followingCased[$index] ? 0x3C2 : 0x3C3;
			}
			else
			{
				array_push($result, ...(Unicode18::LOWERCASE[$point] ?? [$point]));
			}
			if (!self::contains(Unicode18::CASE_IGNORABLE, $point))
			{
				$precedingCased = self::contains(Unicode18::CASED, $point);
			}
		}

		return $result;
	}

	private static function contains(array $ranges, int $point): bool
	{
		$left = 0;
		$right = count($ranges) - 1;
		while ($left <= $right)
		{
			$middle = intdiv($left + $right, 2);
			[$start, $end] = $ranges[$middle];
			if ($point < $start)
			{
				$right = $middle - 1;
			}
			elseif ($point > $end)
			{
				$left = $middle + 1;
			}
			else
			{
				return true;
			}
		}

		return false;
	}

	private static function isAsciiDigit(int $point): bool
	{
		return $point >= 0x30 && $point <= 0x39;
	}
}
