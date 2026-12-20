<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\BlocksBuilder\Entity;

enum Field: string
{
	case Text = 'text';
	case Id = 'id';
	case Size = 'size';
	case Status = 'status';
	case ImageUrl = 'imageUrl';
	case Rows = 'rows';
	case Elements = 'elements';
	case Icon = 'icon';
	case Color = 'color';
	case Type = 'type';
	case Fold = 'fold';
	case Title = 'title';
	case Sources = 'sources';
	case Buttons = 'buttons';
	case FileIds = 'fileIds';
	case Background = 'background';
	case FileId = 'fileId';
	case Progress = 'progress';
	case IsService = 'isService';
	case Footer = 'footer';
	case FooterSpacing = 'footerSpacing';
	case Action = 'action';
}
