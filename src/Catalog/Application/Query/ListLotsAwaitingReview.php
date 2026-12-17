<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The curator's queue. Not paged: a queue that needs paging is a queue that
 * has stopped being worked, and the number worth watching then is its depth
 * rather than its second page.
 */
final readonly class ListLotsAwaitingReview {}
