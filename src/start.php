<?php
declare(strict_types=1);

namespace Portal;

use InvalidArgumentException;

final class InputError extends InvalidArgumentException {}

require_once __DIR__.'/Store.php';
require_once __DIR__.'/Order.php';

require_once __DIR__.'/Workflow.php';
require_once __DIR__.'/Journal.php';
