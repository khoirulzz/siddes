<?php

namespace App\Support;

use App\Models\VillageActivity;
use LogicException;

class DatabaseExpressions
{
    public static function activityYear(): string
    {
        // Use the model's connection and a fixed column, never request input.
        return match ((new VillageActivity)->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => 'YEAR(activity_date)',
            'pgsql' => 'CAST(EXTRACT(YEAR FROM activity_date) AS INTEGER)',
            'sqlite' => "CAST(strftime('%Y', activity_date) AS INTEGER)",
            default => throw new LogicException('Unsupported activity year database driver.'),
        };
    }
}
