<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WhatsAppQueue
{
    public static function connection(bool $outbound = false): string
    {
        $name = $outbound ? config('whatsapp.outbound_connection') : config('queue.default');
        $driver = config("queue.connections.$name.driver");

        return in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true) ? $name : 'database';
    }

    public static function sharesTransaction(string $connection): bool
    {
        return config("queue.connections.$connection.driver") === 'database'
            && (config("queue.connections.$connection.connection") ?: DB::getDefaultConnection()) === DB::getDefaultConnection();
    }
}
