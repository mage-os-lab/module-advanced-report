<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Model\Preset;

/**
 * Marks a preset query whose results are the same whatever order statuses count as sales, so that its cached report
 * is served without reading them. Any other preset query is taken to depend on them. The dataset and the metrics of the
 * preset are not looked at: a marked query has to ignore the statuses for everything its preset can request.
 */
interface IgnoresOrderStatusInterface
{
}
