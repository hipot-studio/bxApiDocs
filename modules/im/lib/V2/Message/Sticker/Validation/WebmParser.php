<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker\Validation;

/**
 * Reads the head of a WebM file and takes video track metadata out of the EBML structure.
 * Trusts the content only: neither file name nor client mime type takes part in the decision.
 * The timing is read twice, as the header declares it and as the frames of the clusters make it, and so
 * are the sides: as the container declares them and as the frames of the stream name them.
 * The reading is structural and goes as far as the headers of the frames: what a frame says of itself
 * is checked, what its body encodes is not - that takes a decoder of the codec, and the parser has none.
 */
class WebmParser
{
	public const MAX_READ_LENGTH = 262144;

	private const DOC_TYPE_WEBM = 'webm';

	/** EBML element ids, https://www.matroska.org/technical/elements.html */
	private const ID_EBML = 0x1A45DFA3;
	private const ID_DOC_TYPE = 0x4282;
	private const ID_SEGMENT = 0x18538067;
	private const ID_INFO = 0x1549A966;
	private const ID_TIMECODE_SCALE = 0x2AD7B1;
	private const ID_DURATION = 0x4489;
	private const ID_TRACKS = 0x1654AE6B;
	private const ID_TRACK_ENTRY = 0xAE;
	private const ID_TRACK_NUMBER = 0xD7;
	private const ID_TRACK_TYPE = 0x83;
	private const ID_CODEC_ID = 0x86;
	private const ID_DEFAULT_DURATION = 0x23E383;
	private const ID_VIDEO = 0xE0;
	private const ID_PIXEL_WIDTH = 0xB0;
	private const ID_PIXEL_HEIGHT = 0xBA;
	private const ID_ALPHA_MODE = 0x53C0;
	private const ID_CLUSTER = 0x1F43B675;
	private const ID_CLUSTER_TIMECODE = 0xE7;
	private const ID_SILENT_TRACKS = 0x5854;
	private const ID_POSITION = 0xA7;
	private const ID_PREV_SIZE = 0xAB;
	private const ID_SIMPLE_BLOCK = 0xA3;
	private const ID_BLOCK_GROUP = 0xA0;
	private const ID_ENCRYPTED_BLOCK = 0xAF;
	private const ID_BLOCK = 0xA1;
	private const ID_BLOCK_DURATION = 0x9B;
	private const ID_BLOCK_ADDITIONS = 0x75A1;
	private const ID_BLOCK_MORE = 0xA6;
	private const ID_BLOCK_ADD_ID = 0xEE;
	private const ID_BLOCK_ADDITIONAL = 0xA5;
	/** Global elements, RFC 9559 5.1: a checksum and a filler stand within any master element */
	private const ID_CRC_32 = 0xBF;
	private const ID_VOID = 0xEC;

	/**
	 * Children of a Cluster, RFC 9559 5.1.3: the first element outside this set ends a Cluster of unknown size.
	 * The global elements belong to every master element, so a Cluster keeps running through them: a checksum
	 * at the head of a Cluster is no broken file, and a filler between two blocks ends neither of them.
	 */
	private const CLUSTER_CHILD_IDS = [
		self::ID_CLUSTER_TIMECODE,
		self::ID_SILENT_TRACKS,
		self::ID_POSITION,
		self::ID_PREV_SIZE,
		self::ID_SIMPLE_BLOCK,
		self::ID_BLOCK_GROUP,
		self::ID_ENCRYPTED_BLOCK,
		self::ID_CRC_32,
		self::ID_VOID,
	];

	/** The addition of a block carrying the alpha channel of its frame, WebM container guidelines */
	private const BLOCK_ADD_ID_ALPHA = 1;

	/** A block starts with the number of its track, then a two-byte timecode relative to the cluster and a byte of flags */
	private const BLOCK_HEADER_TAIL_LENGTH = 3;
	/** Lacing bits of the block flags: none, Xiph, fixed-size or EBML lacing */
	private const BLOCK_LACING_MASK = 0x06;
	private const BLOCK_LACING_XIPH = 0x02;
	private const BLOCK_LACING_FIXED = 0x04;
	/** A Xiph lace size is a run of bytes added up, and a byte of 255 says the run goes on */
	private const XIPH_LACE_CONTINUATION = 0xFF;
	private const BLOCK_TIMECODE_SIGN = 0x8000;
	private const BLOCK_TIMECODE_RANGE = 0x10000;

	/**
	 * Uncompressed header of a VP9 frame, VP9 Bitstream Specification 6.2: the marker, the profile, the type
	 * of the frame, the sync code and the colour config of the frames carrying them and the references of an
	 * inter frame stand before the size of the frame, so the size lies within the first dozen bytes.
	 */
	private const VP9_FRAME_MARKER = 2;
	private const VP9_KEY_FRAME = 0;
	private const VP9_SYNC_CODE = 0x498342;
	private const VP9_COLOR_SPACE_RGB = 7;
	/** A frame refers to three frames decoded before it at most, and may take the size of any of them */
	private const VP9_REFERENCE_FRAMES = 3;
	private const VP9_HEAD_LENGTH = 16;

	/**
	 * Superframe index, VP9 Bitstream Specification 6.3: a payload may carry several frames one after
	 * another, and the index closing it names the length of each. The index stands between two copies of
	 * one marker byte, which tells how many frames it names and how many bytes each of the lengths takes.
	 */
	private const VP9_SUPERFRAME_MARKER_MASK = 0xE0;
	private const VP9_SUPERFRAME_MARKER = 0xC0;
	private const VP9_SUPERFRAME_COUNT_MASK = 0x07;
	private const VP9_SUPERFRAME_LENGTH_SHIFT = 3;
	private const VP9_SUPERFRAME_LENGTH_MASK = 0x03;
	private const VP9_SUPERFRAME_MARKER_COUNT = 2;

	private const TRACK_TYPE_VIDEO = 1;
	private const DEFAULT_TIMECODE_SCALE = 1000000;
	private const NANOSECONDS_IN_MILLISECOND = 1000000;
	private const NANOSECONDS_IN_SECOND = 1000000000;
	private const MILLISECONDS_IN_SECOND = 1000;

	/** A scale is a length in nanoseconds: below a nanosecond and above a second it is not a scale at all */
	private const MIN_TIMECODE_SCALE = 1;
	private const MAX_TIMECODE_SCALE = self::NANOSECONDS_IN_SECOND;

	/**
	 * A readable file needs a few hundred elements at most, while a buffer of minimal elements holds
	 * tens of thousands: the budget keeps the cost of an unreadable file close to the cost of a readable one.
	 */
	private const MAX_PARSED_ELEMENTS = 20000;

	private const CODEC_MAP = [
		'V_VP8' => WebmMetadata::CODEC_VP8,
		'V_VP9' => WebmMetadata::CODEC_VP9,
		'V_AV1' => WebmMetadata::CODEC_AV1,
	];

	private const EMPTY_VIDEO_TRACK = [
		'number' => null,
		'codec' => null,
		'width' => 0,
		'height' => 0,
		'hasAlpha' => false,
		'frameRate' => null,
		'defaultDuration' => null,
	];

	private const NO_FRAMES = [
		'count' => 0,
		'first' => null,
		'last' => null,
		'end' => null,
		'head' => null,
		'alpha' => null,
		'everyBlockCarriesAlpha' => true,
		'codedWidth' => null,
		'codedHeight' => null,
	];

	private int $elementBudget = 0;

	/**
	 * Returns metadata of the WebM container, or null when the content is not a readable WebM.
	 *
	 * @param string $bytes head of the file, only the first self::MAX_READ_LENGTH bytes are read
	 * @return WebmMetadata|null
	 */
	public function parse(string $bytes): ?WebmMetadata
	{
		$bytes = substr($bytes, 0, self::MAX_READ_LENGTH);
		$this->elementBudget = self::MAX_PARSED_ELEMENTS;

		try
		{
			return $this->readMetadata($bytes);
		}
		catch (\UnexpectedValueException)
		{
			return null;
		}
	}

	/**
	 * Tells whether the content declares itself a WebM container, no matter if the body is readable.
	 *
	 * @param string $bytes head of the file
	 * @return bool
	 */
	public function isWebmContainer(string $bytes): bool
	{
		$bytes = substr($bytes, 0, self::MAX_READ_LENGTH);
		$this->elementBudget = self::MAX_PARSED_ELEMENTS;

		$end = strlen($bytes);

		try
		{
			$header = $this->readEbmlHeader($bytes, $end);
			if ($header === null)
			{
				return false;
			}

			return $this->readChildString($bytes, $header, self::ID_DOC_TYPE, $end) === self::DOC_TYPE_WEBM;
		}
		catch (\UnexpectedValueException)
		{
			return false;
		}
	}

	private function readMetadata(string $bytes): ?WebmMetadata
	{
		$end = strlen($bytes);

		$header = $this->readEbmlHeader($bytes, $end);
		if ($header === null)
		{
			return null;
		}

		if ($this->readChildString($bytes, $header, self::ID_DOC_TYPE, $end) !== self::DOC_TYPE_WEBM)
		{
			return null;
		}

		$segment = $this->findChild($bytes, $header['end'], $end, self::ID_SEGMENT);
		// a file within the weight of a sticker is read as a whole, so a segment declared longer than the data
		// is a cut-off file: the clusters it kept would pass for the whole animation
		if ($segment === null || $segment['end'] > $end)
		{
			return null;
		}

		$tracks = $this->findChildIn($bytes, $segment, self::ID_TRACKS, $end);
		// tracks always live at the very beginning, so a section running past the read head means a cut-off file
		if ($tracks === null || $tracks['end'] > $end)
		{
			return null;
		}

		$video = $this->readVideoTrack($bytes, $tracks, $end);
		$scale = $this->readTimecodeScale($bytes, $segment, $end);
		$laceStep = $this->readLaceStep($video['defaultDuration'], $scale);
		$frames = $this->readVideoFrames($bytes, $segment, $video['number'], $end, $video['codec'], $laceStep);
		$timing = $this->measureTiming($frames, $scale, $video['frameRate']);
		$hasAlpha = $video['hasAlpha'] && $this->carriesAlphaChannel($frames);
		$codedSize = $this->readCodedSize($video['codec'], $frames, $hasAlpha ? $frames['alpha'] : null);

		return new WebmMetadata(
			$video['codec'],
			$video['width'],
			$video['height'],
			$this->readDuration($bytes, $segment, $scale, $end),
			$hasAlpha,
			$video['frameRate'],
			$video['frameRate'] !== null,
			$timing['frameCount'],
			$timing['duration'],
			$timing['frameRate'],
			$codedSize['width'],
			$codedSize['height'],
			$scale / self::NANOSECONDS_IN_MILLISECOND,
		);
	}

	/**
	 * @return array{id: int, start: int, end: int}|null
	 */
	private function readEbmlHeader(string $bytes, int $end): ?array
	{
		$header = $this->readElementHeader($bytes, 0, $end);

		return $header !== null && $header['id'] === self::ID_EBML ? $header : null;
	}

	/**
	 * @param array{id: int, start: int, end: int} $tracks
	 * @return array{number: ?int, codec: ?string, width: int, height: int, hasAlpha: bool, frameRate: ?float,
	 *   defaultDuration: ?int} the declared length of a frame is told in nanoseconds
	 */
	private function readVideoTrack(string $bytes, array $tracks, int $end): array
	{
		$track = $this->findVideoTrackEntry($bytes, $tracks, $end);
		if ($track === null)
		{
			return self::EMPTY_VIDEO_TRACK;
		}

		$codecId = $this->readChildString($bytes, $track, self::ID_CODEC_ID, $end);
		$defaultDuration = $this->readChildInt($bytes, $track, self::ID_DEFAULT_DURATION, $end);
		$video = $this->findChildIn($bytes, $track, self::ID_VIDEO, $end);

		$frameRate = null;
		if ($defaultDuration !== null && $defaultDuration > 0)
		{
			$frameRate = self::NANOSECONDS_IN_SECOND / $defaultDuration;
		}

		return [
			'number' => $this->readChildInt($bytes, $track, self::ID_TRACK_NUMBER, $end),
			'codec' => $codecId === null ? null : (self::CODEC_MAP[$codecId] ?? null),
			'width' => $video === null ? 0 : ($this->readChildInt($bytes, $video, self::ID_PIXEL_WIDTH, $end) ?? 0),
			'height' => $video === null ? 0 : ($this->readChildInt($bytes, $video, self::ID_PIXEL_HEIGHT, $end) ?? 0),
			'hasAlpha' => $video !== null && $this->readChildInt($bytes, $video, self::ID_ALPHA_MODE, $end) === 1,
			'frameRate' => $frameRate,
			'defaultDuration' => $defaultDuration,
		];
	}

	/**
	 * The video track of the container, and the only track the container may hold. A recipient receives
	 * the container as a whole, so every track of it stands before the decoder of a client, whichever one
	 * that client picks to play: a track these checks never looked at would reach that decoder with sides,
	 * a codec and a timing nobody held to a limit. A sticker is one track, and a container carrying a
	 * second one is no container of a sticker.
	 *
	 * @param array{id: int, start: int, end: int} $tracks
	 * @return array{id: int, start: int, end: int}|null
	 */
	private function findVideoTrackEntry(string $bytes, array $tracks, int $end): ?array
	{
		$scanEnd = min($tracks['end'], $end);
		$offset = $tracks['start'];
		$video = null;
		$entries = 0;

		while ($offset < $scanEnd)
		{
			$entry = $this->readElementHeader($bytes, $offset, $scanEnd);
			if ($entry === null)
			{
				return null;
			}

			if ($entry['id'] === self::ID_TRACK_ENTRY)
			{
				$entries++;
				if ($entries > 1)
				{
					throw new \UnexpectedValueException('EBML container holds more than one track');
				}

				if ($this->readChildInt($bytes, $entry, self::ID_TRACK_TYPE, $end) === self::TRACK_TYPE_VIDEO)
				{
					$video = $entry;
				}
			}

			if ($entry['end'] >= $scanEnd)
			{
				break;
			}

			$offset = $entry['end'];
		}

		return $video;
	}

	/**
	 * The scale is the unit of every timecode of the file, declared or taken from a block. A file that names
	 * none keeps the unit of the format; a file that names one that cannot be a unit is unreadable.
	 *
	 * @param array{id: int, start: int, end: int} $segment
	 * @return int nanoseconds in one unit of a timecode
	 */
	private function readTimecodeScale(string $bytes, array $segment, int $end): int
	{
		$info = $this->findChildIn($bytes, $segment, self::ID_INFO, $end);
		if ($info === null)
		{
			return self::DEFAULT_TIMECODE_SCALE;
		}

		$scale = $this->readChildInt($bytes, $info, self::ID_TIMECODE_SCALE, $end) ?? self::DEFAULT_TIMECODE_SCALE;
		if ($scale < self::MIN_TIMECODE_SCALE || $scale > self::MAX_TIMECODE_SCALE)
		{
			throw new \UnexpectedValueException('EBML timecode scale is out of range');
		}

		return $scale;
	}

	/**
	 * The length is the word of the file, so a declared length that cannot be read leaves the container
	 * unreadable rather than of unknown length: a number of the wrong size and a result that is not a
	 * finite positive number must not pass for a length nobody declared.
	 * A file that names no length at all keeps its old answer: it is a container of unknown declared length.
	 *
	 * @param array{id: int, start: int, end: int} $segment
	 * @param int $scale nanoseconds in one unit of a timecode
	 */
	private function readDuration(string $bytes, array $segment, int $scale, int $end): ?float
	{
		$info = $this->findChildIn($bytes, $segment, self::ID_INFO, $end);
		if ($info === null)
		{
			return null;
		}

		$duration = $this->findChildIn($bytes, $info, self::ID_DURATION, $end);
		if ($duration === null)
		{
			return null;
		}

		$scaledDuration = $this->readFloat($bytes, $duration, $end);
		if ($scaledDuration === null)
		{
			throw new \UnexpectedValueException('EBML duration is not a readable number');
		}

		$milliseconds = $scaledDuration * $scale / self::NANOSECONDS_IN_MILLISECOND;
		if (!is_finite($milliseconds) || $milliseconds <= 0)
		{
			throw new \UnexpectedValueException('EBML duration is not a length');
		}

		return $milliseconds;
	}

	/**
	 * The step of a lace: the frames a laced block carries stand one declared length of a frame apart,
	 * told in units of the timecodes the blocks are placed by.
	 *
	 * @param int|null $defaultDuration length of a frame the track declares, nanoseconds
	 * @param int $scale nanoseconds in one unit of a timecode
	 */
	private function readLaceStep(?int $defaultDuration, int $scale): ?float
	{
		return $defaultDuration === null || $defaultDuration <= 0 ? null : $defaultDuration / $scale;
	}

	/**
	 * Walks the clusters of the segment and counts the frames of the video track by their blocks: the
	 * timecodes of the blocks are the timing a player follows, whatever the header declares.
	 *
	 * The clusters of a file within the weight of a sticker fit into the read head as a whole, so a cluster
	 * running past it means a cut-off file, and a cut-off file is unreadable: the frames past the head would
	 * count for nothing, and a length measured on a part of the file is not a length.
	 *
	 * @param array{id: int, start: int, end: int} $segment
	 * @param int|null $trackNumber number of the video track, null when the file has none
	 * @param string|null $codec codec of the video track, the one the frames are read by
	 * @param float|null $laceStep length of a frame in units of a timecode, null when the track declares none
	 * @return array{count: int, first: int|null, last: int|null, end: int|null, head: string|null,
	 *   alpha: string|null, everyBlockCarriesAlpha: bool, codedWidth: int|null, codedHeight: int|null}
	 *   the frames the track shows, timecodes in units of the timecode scale, the instant the blocks name
	 *   as the end of the last of them, the head of the first frame of the track with the head of its alpha
	 *   channel, whether every block of the track carries a channel of every frame it shows, and the largest
	 *   size named behind the first frame - by the frames themselves and by the alpha channels travelling
	 *   beside them
	 */
	private function readVideoFrames(
		string $bytes,
		array $segment,
		?int $trackNumber,
		int $end,
		?string $codec,
		?float $laceStep
	): array
	{
		$frames = self::NO_FRAMES;
		if ($trackNumber === null)
		{
			return $frames;
		}

		$scanEnd = min($segment['end'], $end);
		$offset = $segment['start'];

		while ($offset < $scanEnd)
		{
			$element = $this->readElementHeader($bytes, $offset, $scanEnd);
			if ($element === null)
			{
				throw new \UnexpectedValueException('EBML segment holds an unreadable element');
			}

			if ($element['id'] === self::ID_CLUSTER)
			{
				if ($element['end'] > $end)
				{
					throw new \UnexpectedValueException('EBML cluster runs past the read head');
				}

				$this->readClusterFrames($bytes, $element, $trackNumber, $end, $codec, $laceStep, $frames);
			}

			if ($element['end'] >= $scanEnd)
			{
				break;
			}

			$offset = $element['end'];
		}

		return $frames;
	}

	/**
	 * @param array{id: int, start: int, end: int} $cluster
	 * @param array $frames frames of the track gathered so far
	 */
	private function readClusterFrames(
		string $bytes,
		array $cluster,
		int $trackNumber,
		int $end,
		?string $codec,
		?float $laceStep,
		array &$frames
	): void
	{
		$clusterTimecode = $this->readChildInt($bytes, $cluster, self::ID_CLUSTER_TIMECODE, $end);
		if ($clusterTimecode === null)
		{
			throw new \UnexpectedValueException('EBML cluster has no timecode');
		}

		$offset = $cluster['start'];

		while ($offset < $cluster['end'])
		{
			$element = $this->readElementHeader($bytes, $offset, $cluster['end']);
			if ($element === null || $element['end'] > $cluster['end'])
			{
				throw new \UnexpectedValueException('EBML cluster holds an unreadable element');
			}

			$block = null;
			if ($element['id'] === self::ID_SIMPLE_BLOCK)
			{
				$block = $element;
			}
			elseif ($element['id'] === self::ID_BLOCK_GROUP)
			{
				$block = $this->findChildIn($bytes, $element, self::ID_BLOCK, $end);
				if ($block !== null && $block['end'] > $element['end'])
				{
					throw new \UnexpectedValueException('EBML block runs past its group');
				}
			}

			if ($block !== null)
			{
				$framesBefore = $frames['count'];
				$blockDuration = $element['id'] === self::ID_BLOCK_GROUP
					? $this->readChildInt($bytes, $element, self::ID_BLOCK_DURATION, $end)
					: null
				;

				$this->countBlockFrames(
					$bytes,
					$block,
					$clusterTimecode,
					$trackNumber,
					$codec,
					$laceStep,
					$blockDuration,
					$frames,
				);

				// a block that brought no frame is a block of another track and says nothing of this one
				$blockIsOfTheTrack = $frames['count'] > $framesBefore;

				// the channel is asked of every block until one is found without it: the answer of the track
				// is settled by then, and the blocks behind it would only spend the budget of the reading
				if ($blockIsOfTheTrack && $frames['everyBlockCarriesAlpha'])
				{
					$blockFrames = $frames['count'] - $framesBefore;
					$alpha = $element['id'] === self::ID_BLOCK_GROUP
						? $this->readAlphaPayload($bytes, $element, $end, $codec)
						: null
					;

					// the channel of the first block answers for the start of its own stream and is read
					// where the sides of the animation are read; the channels behind it are held to the very
					// same header the frames behind the first frame are, and by the very same limit: a channel
					// is a stream of its own, and a decoder gives it a surface of the sides it names
					if ($framesBefore === 0)
					{
						$frames['alpha'] = $alpha[0] ?? null;
						$laterHeads = array_slice($alpha ?? [], 1);
					}
					else
					{
						$laterHeads = $alpha ?? [];
					}

					if ($codec === WebmMetadata::CODEC_VP9)
					{
						// a channel written as a superframe carries frames behind the one the stream starts
						// with, and each of them names a size of its own
						foreach ($laterHeads as $head)
						{
							$this->holdDeclaredSize($head, $frames);
						}
					}

					// a channel is a frame beside every frame shown: a block showing more frames than its
					// channel does shows the rest of them without one, as opaque as a block carrying none
					$frames['everyBlockCarriesAlpha'] = $alpha !== null
						&& $this->countShownFrames($alpha, $codec) === $blockFrames
					;
				}
			}

			$offset = $element['end'];
		}
	}

	/**
	 * A block of the video track is a frame, or several of them when the block is laced; the timecode of
	 * the block is the time of the frame it leads with, and the frames laced behind it stand one step of
	 * a lace apart. A payload of VP9 may pack several frames of its own as a superframe, and such a payload
	 * counts for the frames it puts on the screen: see countShownFrames(). Blocks of other tracks are not
	 * frames of the animation.
	 *
	 * @param array{id: int, start: int, end: int} $block
	 * @param float|null $laceStep length of a frame in units of a timecode
	 * @param int|null $blockDuration time the frames of the block are shown for, in units of a timecode,
	 *   null for a block naming none
	 * @param array $frames frames of the track gathered so far
	 */
	private function countBlockFrames(
		string $bytes,
		array $block,
		int $clusterTimecode,
		int $trackNumber,
		?string $codec,
		?float $laceStep,
		?int $blockDuration,
		array &$frames
	): void
	{
		$number = $this->readVint($bytes, $block['start'], $block['end'], false);
		if (
			$number === null
			|| $number['unknown']
			|| $number['next'] + self::BLOCK_HEADER_TAIL_LENGTH > $block['end']
		)
		{
			throw new \UnexpectedValueException('EBML block header is unreadable');
		}

		if ($number['value'] !== $trackNumber)
		{
			return;
		}

		$relativeTimecode = unpack('n', substr($bytes, $number['next'], 2))[1];
		if ($relativeTimecode >= self::BLOCK_TIMECODE_SIGN)
		{
			$relativeTimecode -= self::BLOCK_TIMECODE_RANGE;
		}

		$lacing = $this->readLacing(
			$bytes,
			$number['next'] + self::BLOCK_HEADER_TAIL_LENGTH,
			$block['end'],
			ord($bytes[$number['next'] + 2]) & self::BLOCK_LACING_MASK,
		);

		$trackHasNoFrameYet = $frames['count'] === 0;
		$shownFrames = 0;
		foreach ($lacing['offsets'] as $index => $frame)
		{
			// nothing but the size a frame names of itself is read out of it, and only a VP9 stream names one
			if (!$trackHasNoFrameYet && $codec !== WebmMetadata::CODEC_VP9)
			{
				break;
			}

			$heads = $this->readPayloadHeads($bytes, $frame['start'], $frame['length'], $codec);
			foreach ($heads as $position => $head)
			{
				// the first frame of the track is the one a decoder starts from, and its header is the word
				// of the codec
				if ($trackHasNoFrameYet && $index === 0 && $position === 0)
				{
					$frames['head'] = $head;
				}
				elseif ($codec === WebmMetadata::CODEC_VP9)
				{
					$this->holdDeclaredSize($head, $frames);
				}
			}

			$shownFrames += $this->countShownFrames($heads, $codec);
		}

		// a stream of any other codec is not taken apart, so a laced frame of it is a frame shown
		$blockFrames = $codec === WebmMetadata::CODEC_VP9 ? $shownFrames : $lacing['count'];

		$timecode = $clusterTimecode + $relativeTimecode;
		$lastTimecode = $timecode;
		if ($lacing['count'] > 1)
		{
			// the frames laced behind the first have no timecodes of their own: a stream that declares no
			// length of a frame leaves them nothing to be placed by, and unplaced frames are no timing
			if ($laceStep === null)
			{
				throw new \UnexpectedValueException('EBML laced block names no length of a frame');
			}

			$lastTimecode += (int)round(($lacing['count'] - 1) * $laceStep);
		}

		$frames['count'] += $blockFrames;
		$frames['first'] = $frames['first'] === null ? $timecode : min($frames['first'], $timecode);
		$frames['last'] = $frames['last'] === null ? $lastTimecode : max($frames['last'], $lastTimecode);

		// a block may name the time its frames are shown for, and a block naming one runs to the end it
		// names rather than to the frame behind it: the last of such blocks is where the animation ends,
		// and a file measured by its frames alone would end at the timecode of the very last one
		if ($blockDuration !== null)
		{
			$blockEnd = $timecode + $blockDuration;
			$frames['end'] = $frames['end'] === null ? $blockEnd : max($frames['end'], $blockEnd);
		}
	}

	/**
	 * Frames a payload puts on the screen. A superframe of VP9 packs frames a decoder decodes without showing
	 * - a frame kept for the frames behind it to refer to - beside the frame it shows, so the frames decoded
	 * are not the frames played, and the rate a player follows is made of the shown ones: a payload showing
	 * several frames shows them all at the one time of its block, and such a stream is played faster than
	 * its blocks stand apart. A payload showing none of its frames still counts for one: a decoder decodes
	 * it in its turn, and the block it lies in holds a time of its own. A stream of any other codec is not
	 * taken apart, so a payload of it is the one frame it is.
	 *
	 * @param string[] $heads heads of the frames the payload carries
	 */
	private function countShownFrames(array $heads, ?string $codec): int
	{
		if ($codec !== WebmMetadata::CODEC_VP9)
		{
			return 1;
		}

		$shown = 0;
		foreach ($heads as $head)
		{
			if ($this->isVp9FrameShown($head))
			{
				$shown++;
			}
		}

		return max(1, $shown);
	}

	/**
	 * Whether a VP9 frame is put on the screen: a frame shown again is, and any other frame says so right
	 * behind its kind.
	 */
	private function isVp9FrameShown(string $frame): bool
	{
		$bit = 0;
		if ($this->readBits($frame, $bit, 2) !== self::VP9_FRAME_MARKER)
		{
			throw new \UnexpectedValueException('VP9 payload is no frame');
		}

		$this->readVp9Profile($frame, $bit);

		if ($this->readBits($frame, $bit, 1) === 1)
		{
			return true;
		}

		// frame_type says nothing of showing
		$this->readBits($frame, $bit, 1);

		return $this->readBits($frame, $bit, 1) === 1;
	}

	/**
	 * Heads of the frames a payload carries. A payload is one frame as a rule, but VP9 also writes a
	 * superframe: several frames one after another, closed by an index naming the length of each. Such a
	 * payload is taken apart, so that a frame standing behind the first one inside the very same payload is
	 * held to its own header and by the same limit as a frame of a block of its own. Read as a single frame,
	 * it would name a decoder any size it liked and reach it unchecked.
	 *
	 * @return string[] heads of the frames the payload carries, the first of them first
	 */
	private function readPayloadHeads(string $bytes, int $start, int $length, ?string $codec): array
	{
		$lengths = $codec === WebmMetadata::CODEC_VP9
			? $this->readSuperframeLengths($bytes, $start, $length)
			: null
		;

		if ($lengths === null)
		{
			return [substr($bytes, $start, min(self::VP9_HEAD_LENGTH, $length))];
		}

		$heads = [];
		$offset = $start;

		foreach ($lengths as $frameLength)
		{
			$heads[] = substr($bytes, $offset, min(self::VP9_HEAD_LENGTH, $frameLength));
			$offset += $frameLength;
		}

		return $heads;
	}

	/**
	 * Lengths of the frames a superframe index names, null when the payload closes with no index of its own.
	 * The bytes of a frame may end in anything, the marker of an index among them, so an index is taken for
	 * one only when it is written whole and its lengths measure the payload out exactly. A payload failing
	 * that is read as the single frame a decoder finding no index in it reads as well.
	 *
	 * @return int[]|null
	 */
	private function readSuperframeLengths(string $bytes, int $start, int $length): ?array
	{
		if ($length < self::VP9_SUPERFRAME_MARKER_COUNT)
		{
			return null;
		}

		$marker = ord($bytes[$start + $length - 1]);
		if (($marker & self::VP9_SUPERFRAME_MARKER_MASK) !== self::VP9_SUPERFRAME_MARKER)
		{
			return null;
		}

		$count = ($marker & self::VP9_SUPERFRAME_COUNT_MASK) + 1;
		$lengthSize = (($marker >> self::VP9_SUPERFRAME_LENGTH_SHIFT) & self::VP9_SUPERFRAME_LENGTH_MASK) + 1;
		$indexLength = self::VP9_SUPERFRAME_MARKER_COUNT + $count * $lengthSize;

		// the index stands between two copies of its marker, and the copy at the front is what tells it from
		// a frame that merely ends in the same byte
		if ($length < $indexLength || ord($bytes[$start + $length - $indexLength]) !== $marker)
		{
			return null;
		}

		$lengths = [];
		$offset = $start + $length - $indexLength + 1;
		$total = 0;

		for ($frame = 0; $frame < $count; $frame++)
		{
			$frameLength = 0;
			// a length is written low byte first
			for ($byte = 0; $byte < $lengthSize; $byte++)
			{
				$frameLength += ord($bytes[$offset + $byte]) << ($byte * 8);
			}

			$lengths[] = $frameLength;
			$total += $frameLength;
			$offset += $lengthSize;
		}

		if ($total !== $length - $indexLength || min($lengths) < 1)
		{
			return null;
		}

		return $lengths;
	}

	/**
	 * The alpha channel of a frame travels beside the frame itself: the group holding the frame holds an
	 * addition, and the addition numbered 1 is the channel. A block standing outside a group carries no
	 * addition at all, so a stream of such blocks carries no channel either.
	 *
	 * @param array{id: int, start: int, end: int} $group group the block of the frame belongs to
	 * @return string[]|null heads of the frames of the alpha payload, null when the group carries none
	 */
	private function readAlphaPayload(string $bytes, array $group, int $end, ?string $codec): ?array
	{
		$additions = $this->findChildIn($bytes, $group, self::ID_BLOCK_ADDITIONS, $end);
		if ($additions === null)
		{
			return null;
		}

		$scanEnd = min($additions['end'], $end);
		$offset = $additions['start'];

		while ($offset < $scanEnd)
		{
			$addition = $this->readElementHeader($bytes, $offset, $scanEnd);
			if ($addition === null)
			{
				return null;
			}

			if ($addition['id'] === self::ID_BLOCK_MORE)
			{
				$payload = $this->readAlphaOfAddition($bytes, $addition, $end, $codec);
				if ($payload !== null)
				{
					return $payload;
				}
			}

			if ($addition['end'] >= $scanEnd)
			{
				break;
			}

			$offset = $addition['end'];
		}

		return null;
	}

	/**
	 * @param array{id: int, start: int, end: int} $addition one addition of a block
	 * @return string[]|null heads of the frames of the addition, null when it is no alpha channel or holds nothing
	 */
	private function readAlphaOfAddition(string $bytes, array $addition, int $end, ?string $codec): ?array
	{
		// an addition that names no number of its own is the alpha channel: 1 is the default of the format
		$addId = $this->readChildInt($bytes, $addition, self::ID_BLOCK_ADD_ID, $end) ?? self::BLOCK_ADD_ID_ALPHA;
		if ($addId !== self::BLOCK_ADD_ID_ALPHA)
		{
			return null;
		}

		$payload = $this->findChildIn($bytes, $addition, self::ID_BLOCK_ADDITIONAL, $end);
		if ($payload === null || $payload['end'] > $end || $payload['end'] <= $payload['start'])
		{
			return null;
		}

		// the channel is a stream of the very codec the frames are written in, superframe and all
		return $this->readPayloadHeads($bytes, $payload['start'], $payload['end'] - $payload['start'], $codec);
	}

	/**
	 * Reads how many frames a block holds and where each of them lies. A laced block names its frame count
	 * and, but for fixed-size lacing, the size of every frame except the last one, which takes the rest.
	 * A frame is a byte at the very least, so a block too short for the frames it names holds none of them.
	 *
	 * @param int $dataStart offset right behind the header of the block
	 * @param int $blockEnd offset right behind the block
	 * @param int $lacing lacing bits of the block flags
	 * @return array{count: int, frameStart: int, frameLength: int, offsets: array<array{start: int,
	 *   length: int}>} frames of the block, the first of them and the place of every one
	 */
	private function readLacing(string $bytes, int $dataStart, int $blockEnd, int $lacing): array
	{
		if ($lacing === 0)
		{
			return $this->framesOfBlock(1, $dataStart, $blockEnd - $dataStart, []);
		}

		if ($dataStart >= $blockEnd)
		{
			throw new \UnexpectedValueException('EBML laced block names no frame count');
		}

		$count = ord($bytes[$dataStart]) + 1;
		$offset = $dataStart + 1;

		if ($lacing === self::BLOCK_LACING_FIXED)
		{
			$remaining = $blockEnd - $offset;
			if ($remaining % $count !== 0)
			{
				throw new \UnexpectedValueException('EBML block of fixed-size lacing is no whole number of frames');
			}

			return $this->framesOfBlock($count, $offset, intdiv($remaining, $count), []);
		}

		$sizes = [];
		for ($frame = 1; $frame < $count; $frame++)
		{
			$size = $lacing === self::BLOCK_LACING_XIPH
				? $this->readXiphLaceSize($bytes, $offset, $blockEnd)
				: $this->readEbmlLaceSize($bytes, $offset, $blockEnd, $sizes);
			$sizes[] = $size['value'];
			$offset = $size['next'];
		}

		$sizes[] = $blockEnd - $offset - array_sum($sizes);

		return $this->framesOfBlock($count, $offset, $sizes[0], $sizes);
	}

	/**
	 * @param int[] $sizes sizes of the frames when the lacing names them
	 * @return array{count: int, frameStart: int, frameLength: int}
	 */
	private function framesOfBlock(int $count, int $frameStart, int $frameLength, array $sizes): array
	{
		if (min([$frameLength, ...$sizes]) < 1)
		{
			throw new \UnexpectedValueException('EBML block is shorter than the frames it names');
		}

		// a laced block carries several frames one after another, and any of them may be a key frame of its
		// own: the place of each is kept, so none of them stays unread behind the first
		$offsets = [];
		$start = $frameStart;
		for ($frame = 0; $frame < $count; $frame++)
		{
			$length = $sizes === [] ? $frameLength : ($sizes[$frame] ?? $frameLength);
			$offsets[] = ['start' => $start, 'length' => $length];
			$start += $length;
		}

		return [
			'count' => $count,
			'frameStart' => $frameStart,
			'frameLength' => $frameLength,
			'offsets' => $offsets,
		];
	}

	/**
	 * @return array{value: int, next: int}
	 */
	private function readXiphLaceSize(string $bytes, int $offset, int $end): array
	{
		$size = 0;
		do
		{
			if ($offset >= $end)
			{
				throw new \UnexpectedValueException('EBML block lacing is cut off');
			}

			$byte = ord($bytes[$offset++]);
			$size += $byte;
		}
		while ($byte === self::XIPH_LACE_CONTINUATION);

		return ['value' => $size, 'next' => $offset];
	}

	/**
	 * An EBML lace size is a variable size integer: the first one as it is, every next one a signed difference
	 * from the size before it, shifted by half the range of its length.
	 *
	 * @param int[] $sizes sizes read so far
	 * @return array{value: int, next: int}
	 */
	private function readEbmlLaceSize(string $bytes, int $offset, int $end, array $sizes): array
	{
		$number = $this->readVint($bytes, $offset, $end, false);
		if ($number === null)
		{
			throw new \UnexpectedValueException('EBML block lacing is cut off');
		}

		if ($sizes === [])
		{
			return ['value' => $number['value'], 'next' => $number['next']];
		}

		$bias = (1 << (7 * ($number['next'] - $offset) - 1)) - 1;

		return ['value' => end($sizes) + $number['value'] - $bias, 'next' => $number['next']];
	}

	/**
	 * Turns the frames into a length and a rate. The length runs from the first frame to the last one and
	 * includes the last frame itself, which is shown for the declared duration of a frame when the file
	 * declares one and for the average interval between its frames otherwise. The rate is the number of
	 * intervals between the frames over their span, so it needs two frames at least.
	 *
	 * A block naming the time its frames are shown for is the word of the file about its own end, and it
	 * is held beside the reading of the frames: the length is the later of the two, so a file whose last
	 * block is shown far longer than the interval its frames stand apart is measured by what it names.
	 *
	 * @param array{count: int, first: int|null, last: int|null, end: int|null, head: string|null} $frames
	 * @param int $scale nanoseconds in one unit of a timecode
	 * @param float|null $declaredFrameRate rate the header declares
	 * @return array{frameCount: int, duration: float|null, frameRate: float|null}
	 */
	private function measureTiming(array $frames, int $scale, ?float $declaredFrameRate): array
	{
		if ($frames['count'] === 0)
		{
			return ['frameCount' => 0, 'duration' => null, 'frameRate' => null];
		}

		$spanMilliseconds = ($frames['last'] - $frames['first']) * $scale / self::NANOSECONDS_IN_MILLISECOND;
		$intervals = $frames['count'] - 1;

		$measuredFrameRate = null;
		$averageInterval = 0.0;
		if ($intervals > 0)
		{
			// frames placed on one and the same instant follow no rate: such a file is not an animation a player can follow
			if ($spanMilliseconds <= 0)
			{
				throw new \UnexpectedValueException('EBML video frames share one timecode');
			}

			$measuredFrameRate = $intervals / ($spanMilliseconds / self::MILLISECONDS_IN_SECOND);
			$averageInterval = $spanMilliseconds / $intervals;
		}

		$lastFrameDuration = $declaredFrameRate !== null
			? self::MILLISECONDS_IN_SECOND / $declaredFrameRate
			: $averageInterval;

		$duration = $spanMilliseconds + $lastFrameDuration;
		if ($frames['end'] !== null)
		{
			$namedEnd = ($frames['end'] - $frames['first']) * $scale / self::NANOSECONDS_IN_MILLISECOND;
			$duration = max($duration, $namedEnd);
		}

		return [
			'frameCount' => $frames['count'],
			'duration' => $duration,
			'frameRate' => $measuredFrameRate,
		];
	}

	/**
	 * The sides a decoder works at are written in the stream itself, and a container may declare any sides
	 * over it. A frame of a VP9 stream may name a size of its own, so the largest of the named sizes is what
	 * the stream asks a decoder for: the first frame answers for the start of the stream, the frames behind
	 * it for the rest of what was read. The alpha channel answers beside them: it is a stream of its own, and
	 * a decoder gives it a surface of the sides its own key frame names. The stream of any other codec keeps
	 * the word of its container.
	 *
	 * @param array $frames frames of the video track, holding the largest size named behind the first frame
	 *   by the frames themselves and by the channels beside them
	 * @param string|null $alpha head of the alpha channel of the first frame, null when the frames carry none
	 * @return array{width: int|null, height: int|null}
	 */
	private function readCodedSize(?string $codec, array $frames, ?string $alpha): array
	{
		if ($codec !== WebmMetadata::CODEC_VP9 || $frames['head'] === null)
		{
			return ['width' => null, 'height' => null];
		}

		$first = $this->readVp9KeyFrameSize($frames['head']);
		$channel = $alpha === null ? ['width' => 0, 'height' => 0] : $this->readVp9KeyFrameSize($alpha);

		return [
			'width' => max($first['width'], (int)$frames['codedWidth'], $channel['width']),
			'height' => max($first['height'], (int)$frames['codedHeight'], $channel['height']),
		];
	}

	/**
	 * Whether the frames carry the alpha channel the track declares. A declaration is no transparency: the
	 * channel of a frame is written beside it, and a stream of frames carrying none plays as opaque as a
	 * stream that never declared one, whatever the container says of itself. A container holding no frames
	 * at all is left to answer for the frames it does not have, and its declaration stands as it is.
	 * What the channel itself carries is read where the sides of the stream are read: a VP9 channel is a VP9
	 * stream, and it is held to the header of a key frame just as the first frame of the animation is.
	 *
	 * The channel is asked of every block of the track rather than of the first one: a stream whose blocks
	 * carry it by halves is transparent by halves, and the half that carries nothing is drawn as opaque as
	 * a stream that declared nothing. The block is the unit of the asking because the channel travels as an
	 * addition of the block, and within the block the channel is held to the frames the block shows: a
	 * decoder pairs every shown frame with a frame of the channel, so a block showing several frames - laced,
	 * or packed into one superframe - beside a channel of a single frame shows the rest of them without one.
	 * What a muxer would write is beside the point - the file is checked, not its writer, and a file naming
	 * a channel it does not carry is refused whoever made it.
	 *
	 * @param array $frames frames of the video track
	 */
	private function carriesAlphaChannel(array $frames): bool
	{
		return $frames['count'] === 0 || ($frames['alpha'] !== null && $frames['everyBlockCarriesAlpha']);
	}

	/**
	 * Holds the size a payload standing behind the first frame names of itself - a frame of the animation
	 * or the alpha channel travelling beside one, both of them frames of the very same codec. A payload that
	 * names no size - a frame shown again, a frame taking the size of the frame it refers to - is passed
	 * over: such a frame is decoded at a size some frame before it has already named. A payload carrying no
	 * header of a frame at all is no frame, and a file counting it among its frames is unreadable, just as
	 * one starting with such a payload is: what stands behind the first frame is held to the header the
	 * first one is held to.
	 *
	 * @param array $frames frames of the track gathered so far
	 */
	private function holdDeclaredSize(string $head, array &$frames): void
	{
		$size = $this->readVp9DeclaredSize($head);
		if ($size === null)
		{
			return;
		}

		$frames['codedWidth'] = max((int)$frames['codedWidth'], $size['width']);
		$frames['codedHeight'] = max((int)$frames['codedHeight'], $size['height']);
	}

	/**
	 * Walks the uncompressed header of a VP9 frame up to its size. A stream that begins with anything but a
	 * key frame - no frame at all, a frame shown again, an inter frame, a key frame without its sync code -
	 * is no stream a decoder can start.
	 *
	 * @return array{width: int, height: int}
	 */
	private function readVp9KeyFrameSize(string $frame): array
	{
		$bit = 0;
		if ($this->readBits($frame, $bit, 2) !== self::VP9_FRAME_MARKER)
		{
			throw new \UnexpectedValueException('VP9 stream begins with no frame');
		}

		$profile = $this->readVp9Profile($frame, $bit);

		if ($this->readBits($frame, $bit, 1) !== 0)
		{
			throw new \UnexpectedValueException('VP9 stream begins with a frame shown again');
		}
		if ($this->readBits($frame, $bit, 1) !== self::VP9_KEY_FRAME)
		{
			throw new \UnexpectedValueException('VP9 stream begins with no key frame');
		}

		// show_frame and error_resilient_mode say nothing about the size
		$this->readBits($frame, $bit, 2);
		$this->readVp9SyncCode($frame, $bit);
		$this->skipVp9ColorConfig($frame, $bit, $profile);

		return $this->readVp9Size($frame, $bit);
	}

	/**
	 * Walks the uncompressed header of a VP9 frame up to the size the frame names of itself, whatever kind
	 * of frame it is. A key frame names a size outright, and so does a frame coded on its own; a frame that
	 * refers to the frames decoded before it names one only when it takes none of them. The frames naming
	 * no size are decoded at a size named before them, so the largest of the named sizes stays the size the
	 * stream asks a decoder for.
	 *
	 * @return array{width: int, height: int}|null size the frame names, null when it names none of its own
	 */
	private function readVp9DeclaredSize(string $frame): ?array
	{
		$bit = 0;
		if ($this->readBits($frame, $bit, 2) !== self::VP9_FRAME_MARKER)
		{
			throw new \UnexpectedValueException('VP9 payload is no frame');
		}

		$profile = $this->readVp9Profile($frame, $bit);

		if ($this->readBits($frame, $bit, 1) !== 0)
		{
			// a frame shown again carries no header of its own: it is a frame decoded before
			return null;
		}

		$isKeyFrame = $this->readBits($frame, $bit, 1) === self::VP9_KEY_FRAME;
		$isShown = $this->readBits($frame, $bit, 1) === 1;
		$isErrorResilient = $this->readBits($frame, $bit, 1) === 1;

		if ($isKeyFrame)
		{
			$this->readVp9SyncCode($frame, $bit);
			$this->skipVp9ColorConfig($frame, $bit, $profile);

			return $this->readVp9Size($frame, $bit);
		}

		// only a frame that is not shown may be coded on its own, and the bit saying so stands before the
		// reset of the frame contexts
		$isIntraOnly = false;
		if (!$isShown)
		{
			$isIntraOnly = $this->readBits($frame, $bit, 1) === 1;
		}
		if (!$isErrorResilient)
		{
			$this->readBits($frame, $bit, 2);
		}

		if ($isIntraOnly)
		{
			$this->readVp9SyncCode($frame, $bit);
			// the lowest profile writes no colour config here at all: the specification names it by default
			if ($profile > 0)
			{
				$this->skipVp9ColorConfig($frame, $bit, $profile);
			}

			// refresh flags, the frames this one is put in the place of
			$this->readBits($frame, $bit, 8);

			return $this->readVp9Size($frame, $bit);
		}

		// refresh flags, then the index and the sign bias of each of the three frames this one refers to
		$this->readBits($frame, $bit, 8);
		$this->readBits($frame, $bit, 12);

		return $this->readVp9SizeOfReferringFrame($frame, $bit);
	}

	/**
	 * A frame that refers to the frames decoded before it takes the size of the first one it names, and
	 * writes a size of its own only when it takes none of them.
	 *
	 * @return array{width: int, height: int}|null
	 */
	private function readVp9SizeOfReferringFrame(string $frame, int &$bit): ?array
	{
		for ($reference = 0; $reference < self::VP9_REFERENCE_FRAMES; $reference++)
		{
			if ($this->readBits($frame, $bit, 1) === 1)
			{
				return null;
			}
		}

		return $this->readVp9Size($frame, $bit);
	}

	/**
	 * The profile of a frame stands in two bits apart, the low one first, and the highest profile writes a
	 * reserved bit behind them.
	 */
	private function readVp9Profile(string $frame, int &$bit): int
	{
		$profile = $this->readBits($frame, $bit, 1) | ($this->readBits($frame, $bit, 1) << 1);
		if ($profile === 3)
		{
			$this->readBits($frame, $bit, 1);
		}

		return $profile;
	}

	private function readVp9SyncCode(string $frame, int &$bit): void
	{
		if ($this->readBits($frame, $bit, 24) !== self::VP9_SYNC_CODE)
		{
			throw new \UnexpectedValueException('VP9 frame carries no sync code');
		}
	}

	/**
	 * Both sides of a VP9 frame are written one less than they are: a side of zero is no side at all.
	 *
	 * @return array{width: int, height: int}
	 */
	private function readVp9Size(string $frame, int &$bit): array
	{
		return [
			'width' => $this->readBits($frame, $bit, 16) + 1,
			'height' => $this->readBits($frame, $bit, 16) + 1,
		];
	}

	/**
	 * The colour config takes a bit of depth in the high profiles, three bits of colour space and, but for
	 * RGB, a bit of range, then the subsampling of the odd profiles.
	 */
	private function skipVp9ColorConfig(string $frame, int &$bit, int $profile): void
	{
		if ($profile >= 2)
		{
			$this->readBits($frame, $bit, 1);
		}

		$oddProfile = $profile === 1 || $profile === 3;
		if ($this->readBits($frame, $bit, 3) !== self::VP9_COLOR_SPACE_RGB)
		{
			$this->readBits($frame, $bit, $oddProfile ? 4 : 1);
		}
		elseif ($oddProfile)
		{
			$this->readBits($frame, $bit, 1);
		}
	}

	/**
	 * Reads bits most significant first, the way the header of a VP9 frame is written.
	 */
	private function readBits(string $bytes, int &$bit, int $count): int
	{
		$value = 0;
		for ($read = 0; $read < $count; $read++, $bit++)
		{
			$byte = $bit >> 3;
			if ($byte >= strlen($bytes))
			{
				throw new \UnexpectedValueException('VP9 frame header is cut off');
			}

			$value = ($value << 1) | ((ord($bytes[$byte]) >> (7 - ($bit & 7))) & 1);
		}

		return $value;
	}

	/**
	 * @param array{id: int, start: int, end: int} $parent
	 * @return array{id: int, start: int, end: int}|null
	 */
	private function findChildIn(string $bytes, array $parent, int $childId, int $end): ?array
	{
		return $this->findChild($bytes, $parent['start'], min($parent['end'], $end), $childId);
	}

	/**
	 * @param array{id: int, start: int, end: int} $parent
	 */
	private function readChildInt(string $bytes, array $parent, int $childId, int $end): ?int
	{
		$child = $this->findChildIn($bytes, $parent, $childId, $end);

		return $child === null ? null : $this->readUnsignedInt($bytes, $child, $end);
	}

	/**
	 * @param array{id: int, start: int, end: int} $parent
	 */
	private function readChildString(string $bytes, array $parent, int $childId, int $end): ?string
	{
		$child = $this->findChildIn($bytes, $parent, $childId, $end);

		return $child === null ? null : $this->readString($bytes, $child, $end);
	}

	/**
	 * @return array{id: int, start: int, end: int}|null
	 */
	private function findChild(string $bytes, int $start, int $end, int $childId): ?array
	{
		$offset = $start;

		while ($offset < $end)
		{
			$element = $this->readElementHeader($bytes, $offset, $end);
			if ($element === null)
			{
				return null;
			}

			if ($element['id'] === $childId)
			{
				return $element;
			}

			if ($element['end'] >= $end)
			{
				return null;
			}

			$offset = $element['end'];
		}

		return null;
	}

	/**
	 * Element data may run past the read head: 'end' stays unclamped, callers decide what to do with the tail.
	 *
	 * @return array{id: int, start: int, end: int}|null
	 */
	private function readElementHeader(string $bytes, int $offset, int $end): ?array
	{
		$element = $this->readElementFrame($bytes, $offset, $end);
		if ($element === null)
		{
			return null;
		}

		if (!$element['unknown'])
		{
			return ['id' => $element['id'], 'start' => $element['start'], 'end' => $element['end']];
		}

		// RFC 9559 5.1 allows an unknown size to the Segment and to the Cluster, and a muxer writing into a
		// pipe takes it: it cannot come back to fill in a length. A Segment of unknown size runs to the end of
		// the data, while a Cluster of unknown size ends at the first element that is no child of a Cluster.
		if ($element['id'] === self::ID_SEGMENT)
		{
			return ['id' => $element['id'], 'start' => $element['start'], 'end' => $end];
		}

		if ($element['id'] === self::ID_CLUSTER)
		{
			return [
				'id' => $element['id'],
				'start' => $element['start'],
				'end' => $this->readUnknownClusterEnd($bytes, $element['start'], $end),
			];
		}

		throw new \UnexpectedValueException('EBML element of unknown size');
	}

	/**
	 * Reads the id and the declared length of an element, leaving a length nobody declared unresolved: the
	 * boundary of such an element is read by the caller, and a scan for one must not start another scan.
	 *
	 * @return array{id: int, start: int, end: int, unknown: bool}|null
	 */
	private function readElementFrame(string $bytes, int $offset, int $end): ?array
	{
		if ($this->elementBudget <= 0)
		{
			throw new \UnexpectedValueException('EBML parsing budget is exhausted');
		}
		$this->elementBudget--;

		$id = $this->readVint($bytes, $offset, $end, true);
		if ($id === null)
		{
			return null;
		}

		$size = $this->readVint($bytes, $id['next'], $end, false);
		if ($size === null)
		{
			return null;
		}

		return [
			'id' => $id['value'],
			'start' => $size['next'],
			'end' => $size['unknown'] ? $size['next'] : $size['next'] + $size['value'],
			'unknown' => $size['unknown'],
		];
	}

	/**
	 * A Cluster of unknown size ends where the first element that is no child of a Cluster begins: the next
	 * Cluster, a section of the Segment behind the clusters, or the end of the data. A child of its own that
	 * runs past the read head keeps its declared length, so a cut-off file stays cut off for the caller.
	 * The scan spends the budget of the parsing: a boundary nobody declared costs as much as one that is read.
	 */
	private function readUnknownClusterEnd(string $bytes, int $start, int $end): int
	{
		$offset = $start;

		while ($offset < $end)
		{
			$child = $this->readElementFrame($bytes, $offset, $end);
			if ($child === null || !in_array($child['id'], self::CLUSTER_CHILD_IDS, true))
			{
				break;
			}

			if ($child['unknown'])
			{
				throw new \UnexpectedValueException('EBML element of unknown size');
			}

			$offset = $child['end'];
		}

		return $offset;
	}

	/**
	 * Reads an EBML variable size integer: leading zero bits of the first byte give the total length.
	 * Element ids keep the marker bits, sizes drop them. A size of all-one data bits declares no length
	 * at all: the value it carries is no length, and the caller decides what the element may do with it.
	 *
	 * @return array{value: int, next: int, unknown: bool}|null null when the read head ends inside the number
	 */
	private function readVint(string $bytes, int $offset, int $end, bool $keepMarker): ?array
	{
		if ($offset >= $end)
		{
			return null;
		}

		$first = ord($bytes[$offset]);
		if ($first === 0)
		{
			return null;
		}

		$length = 1;
		for ($marker = 0x80; ($first & $marker) === 0; $marker >>= 1)
		{
			$length++;
		}

		$maxLength = $keepMarker ? 4 : 8;
		if ($length > $maxLength || $offset + $length > $end)
		{
			return null;
		}

		$dataMask = 0xFF >> $length;
		$value = $keepMarker ? $first : ($first & $dataMask);
		$isUnknownSize = ($first & $dataMask) === $dataMask;

		for ($i = 1; $i < $length; $i++)
		{
			$byte = ord($bytes[$offset + $i]);
			$value = ($value << 8) | $byte;
			$isUnknownSize = $isUnknownSize && $byte === 0xFF;
		}

		return ['value' => $value, 'next' => $offset + $length, 'unknown' => !$keepMarker && $isUnknownSize];
	}

	/**
	 * @param array{id: int, start: int, end: int} $element
	 */
	private function readUnsignedInt(string $bytes, array $element, int $end): ?int
	{
		$length = $element['end'] - $element['start'];
		if ($element['end'] > $end || $length < 1 || $length > 8)
		{
			return null;
		}

		$value = 0;
		for ($i = 0; $i < $length; $i++)
		{
			$value = ($value << 8) | ord($bytes[$element['start'] + $i]);
		}

		return $value;
	}

	/**
	 * @param array{id: int, start: int, end: int} $element
	 */
	private function readFloat(string $bytes, array $element, int $end): ?float
	{
		$length = $element['end'] - $element['start'];
		if ($element['end'] > $end || ($length !== 4 && $length !== 8))
		{
			return null;
		}

		// G is a big-endian float, E is a big-endian double
		$unpacked = unpack($length === 4 ? 'G' : 'E', substr($bytes, $element['start'], $length));

		return $unpacked === false ? null : (float)$unpacked[1];
	}

	/**
	 * @param array{id: int, start: int, end: int} $element
	 */
	private function readString(string $bytes, array $element, int $end): ?string
	{
		if ($element['end'] > $end)
		{
			return null;
		}

		return rtrim(substr($bytes, $element['start'], $element['end'] - $element['start']), "\0");
	}
}
