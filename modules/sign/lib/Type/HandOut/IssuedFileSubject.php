<?php

namespace Bitrix\Sign\Type\HandOut;

/**
 * What a link to a handed-out file points at. The kind of the subject and its identifier both enter
 * the signature of the link, so a link to one subject never opens another.
 */
enum IssuedFileSubject: string
{
	/** One snapshot: the copy of one document built for one recipient. Addressed by the member row. */
	case ItemDocument = 'itemDocument';

	/** The kit of one recipient, packed out of their snapshots. Addressed by the position of the operation. */
	case Item = 'item';

	/** The same recipient kit requested by the initiator of the operation. */
	case OperationItem = 'operationItem';

	/** The stored archive of the whole operation, available to its initiator. */
	case Operation = 'operation';
}
