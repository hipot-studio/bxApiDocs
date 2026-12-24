<?php

namespace Bitrix\Location\Routing;

use Bitrix\Main\Result;

final class MatrixResult extends Result
{
	private ?Matrix $matrix = null;

	public function getMatrix(): ?Matrix
	{
		return $this->matrix;
	}

	public function setMatrix(Matrix $matrix): static
	{
		$this->matrix = $matrix;

		return $this;
	}
}
