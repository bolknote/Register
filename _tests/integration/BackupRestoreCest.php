<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace integration;

use Register\Backup\BackupEncryptor;
use Register\Backup\BackupManager;
use Register\Core\Framework\Container;
use Register\Schema\SchemaManager;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise the actual archive, dump utilities and native restore clients. */
final class BackupRestoreCest
{
    public function restoresEncryptedBackupIntoEmptyDatabase(\IntegrationTester $I): void
    {
        $root = sys_get_temp_dir() . '/register-restore-' . bin2hex(random_bytes(8)) . '/';
        mkdir($root . 'pictures', 0700, true);
        try {
            $container = $I->createApplication([
                'backup_dir' => $root . 'backups',
                'image_dir' => $root . 'pictures',
            ])->container;
            $driver = $container->getStringParameter('db_type');
            $entry = $driver === 'sqlite' ? 'database.sqlite' : 'database.sql';
            $media = random_bytes(128);
            file_put_contents($root . 'pictures/sample.png', $media);
            $backup = $container->get(BackupManager::class)->createNow();
            $container->get(BackupEncryptor::class)->decryptFile($backup->path, $root . 'backup.zip');
            $zip = new \ZipArchive();
            $I->assertTrue($zip->open($root . 'backup.zip'));
            $I->assertSame($media, $zip->getFromName('media/sample.png'));
            $json = $zip->getFromName('manifest.json');
            $I->assertIsString($json);
            $manifest = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            $I->assertSame($driver, $manifest['database']['driver']);
            $I->assertSame($entry, $manifest['database']['file']);
            $I->assertTrue($zip->extractTo($root, $entry));
            $zip->close();
            $I->assertSame($manifest['database']['sha256'], hash_file('sha256', $root . $entry));

            if ($driver === 'sqlite') {
                $this->verify($I, new \PDO('sqlite:' . $root . $entry));
            } else {
                $this->restoreSql($I, $container, $driver, $root . $entry);
            }
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    private function restoreSql(\IntegrationTester $I, Container $source, string $driver, string $dump): void
    {
        $host = $source->getStringParameter('db_host');
        $user = $source->getStringParameter('db_username');
        $password = $source->getStringParameter('db_password');
        $target = 'register_restore_' . bin2hex(random_bytes(8));
        // Use a separate autocommit connection for DDL, never the suite's rollback transaction.
        $admin = $source->get(\PDO::class);
        $admin->exec('CREATE DATABASE ' . $target . ($driver === 'mysql' ? ' CHARACTER SET utf8mb4' : ''));
        try {
            $command = $driver === 'mysql'
                ? ['mysql', '--default-character-set=utf8mb4', '--host=' . $host, '--user=' . $user, '--database=' . $target]
                : ['psql', '-X', '--quiet', '--set=ON_ERROR_STOP=1', '--host=' . $host, '--username=' . $user, '--dbname=' . $target];
            $env = getenv();
            $env[$driver === 'mysql' ? 'MYSQL_PWD' : 'PGPASSWORD'] = $password;
            $pipes = [];
            $process = proc_open($command, [
                0 => ['file', $dump, 'rb'],
                1 => ['file', $dump . '.log', 'wb'],
                2 => ['pipe', 'w'],
            ], $pipes, null, $env);
            if (!\is_resource($process)) {
                throw new \RuntimeException('Could not start the database restore client.');
            }

            $error = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $I->assertSame(0, proc_close($process), (string)$error);
            $this->verify($I, new \PDO($driver . ':host=' . $host . ';dbname=' . $target, $user, $password));
        } finally {
            $admin->exec('DROP DATABASE ' . $target);
        }
    }

    private function verify(\IntegrationTester $I, \PDO $restored): void
    {
        $I->assertSame('Main page', $I->grabScalar($restored, 'SELECT title FROM content WHERE parent_id IS NULL ORDER BY id'));
        $I->assertSame('Test site', $I->grabScalar($restored, "SELECT value FROM config WHERE name = 'REGISTER_SITE_NAME'"));

        $generation = $I->grabScalar($restored, "SELECT value FROM config WHERE name = 'REGISTER_SCHEMA_GENERATION'");
        $I->assertSame((string)SchemaManager::CURRENT_GENERATION, $generation);
        $I->assertGreaterThan(0, (int)$I->grabScalar($restored, 'SELECT COUNT(*) FROM users'));
    }
}
