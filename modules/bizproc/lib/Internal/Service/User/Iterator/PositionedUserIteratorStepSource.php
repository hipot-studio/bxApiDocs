<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User\Iterator;

/**
 * A source whose steps are levels of an ordered walk. A step names the level it was taken from
 * ({@see \Bitrix\Bizproc\BaseType\Value\UserIteratorStep::$position}), and a continuation starts after the
 * level of the last step given out: a level passed is not asked again, whoever of it is back.
 */
interface PositionedUserIteratorStepSource extends UserIteratorStepSource
{
	/**
	 * The steps one by one, the availability of a step read when it is computed: the walk of the task node.
	 *
	 * @param list<list<int>> $issued
	 * @param array|null $position the level of the last step given out, as the source named it
	 * @return \Generator<int, \Bitrix\Bizproc\BaseType\Value\UserIteratorStep>
	 */
	public function stepsAfter(array $rules, array $issued, ?array $position): \Generator;

	/**
	 * The same steps for a reading of the whole chain: the availability of every level is read at once.
	 *
	 * @param list<list<int>> $issued
	 * @param array|null $position the level of the last step given out, as the source named it
	 * @return \Generator<int, \Bitrix\Bizproc\BaseType\Value\UserIteratorStep>
	 */
	public function readAfter(array $rules, array $issued, ?array $position): \Generator;
}
