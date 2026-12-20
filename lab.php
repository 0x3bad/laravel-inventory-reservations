<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;

require __DIR__.'/vendor/autoload.php';

const WORKERS = 20;

function connect(): Connection
{
    $manager = new Manager();
    $manager->addConnection([
        'driver' => 'pgsql',
        'host' => 'db',
        'database' => 'lab',
        'username' => 'postgres',
        'password' => 'demo-only',
    ]);
    return $manager->getConnection();
}

function rendezvous(string $directory, string $phase, int $worker): void
{
    touch("$directory/$phase-$worker");
    $deadline = microtime(true) + 30;
    while (count(glob("$directory/$phase-*")) < WORKERS) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out at $phase");
        }
        usleep(1000);
    }
}

function attempt(Connection $db, int $id, bool $locked, string $directory): void
{
    $db->transaction(function () use ($db, $id, $locked, $directory) {
        $product = $db->table('inventory')->where('id', 1);
        if ($locked) {
            $product->lockForUpdate();
        }
        $available = $product->value('available');

        // Force the first unlocked reads to overlap, even on a single CPU.
        if (!$locked && $id < WORKERS) {
            rendezvous($directory, 'read', $id);
        }
        if ($available > 0) {
            $product->update(['available' => $available - 1]);
        }
        $db->table('attempts')->insert(['id' => $id, 'reserved' => $available > 0]);
    });
}

function experiment(int $requests, int $stock, bool $locked): void
{
    $directory = sys_get_temp_dir().'/'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $db = connect();
    $db->statement('CREATE SCHEMA lab_'.basename($directory));
    $schema = 'lab_'.basename($directory);
    $db->statement("SET search_path TO $schema");
    $db->statement('CREATE TABLE inventory (id int PRIMARY KEY, available int NOT NULL CHECK (available >= 0))');
    $db->statement('CREATE TABLE attempts (id int PRIMARY KEY, reserved boolean NOT NULL)');
    $db->table('inventory')->insert(['id' => 1, 'available' => $stock]);
    $db->disconnect();

    $children = [];
    $start = hrtime(true);
    for ($worker = 0; $worker < WORKERS; $worker++) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Cannot start worker');
        }
        if ($pid === 0) {
            $connection = connect();
            $connection->statement("SET search_path TO $schema");
            rendezvous($directory, 'ready', $worker);
            for ($id = $worker; $id < $requests; $id += WORKERS) {
                attempt($connection, $id, $locked, $directory);
            }
            exit(0);
        }
        $children[] = $pid;
    }

    $failed = false;
    foreach ($children as $pid) {
        if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            $failed = true;
        }
    }
    $ms = (hrtime(true) - $start) / 1e6;
    $db = connect();
    $db->statement("SET search_path TO $schema");
    $total = $db->table('attempts')->count();
    $reserved = $db->table('attempts')->where('reserved', true)->count();
    $left = $db->table('inventory')->value('available');
    $db->statement("DROP SCHEMA $schema CASCADE");
    $db->disconnect();
    foreach (glob("$directory/*") as $file) {
        unlink($file);
    }
    rmdir($directory);

    printf("%-10s %8d %6d %8d %8d %5d %8.1f\n",
        $locked ? 'locked' : 'unlocked', $total, $stock, $reserved, $total - $reserved, $left, $ms);
    if ($failed || $total !== $requests) {
        throw new RuntimeException('Incomplete run');
    }
    if ($locked && ($reserved !== min($stock, $requests) || $left + $reserved !== $stock)) {
        throw new RuntimeException('Stock conservation failed');
    }
    if (!$locked && $reserved + $left <= $stock) {
        throw new RuntimeException('Expected a lost update in the unlocked control');
    }
}

echo "Mode       Attempts  Stock Reserved Sold-out  Left       ms\n";
foreach ([[20, 2], [100, 10], [1000, 50]] as [$requests, $stock]) {
    experiment($requests, $stock, false);
    experiment($requests, $stock, true);
}
