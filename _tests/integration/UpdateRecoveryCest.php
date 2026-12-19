<?php
/**
 * @copyright 2026 Register contributors
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace integration;

use Register\Backup\BackupEncryptor;
use Register\Backup\PortableZipWriter;
use Register\Core\Framework\Container;
use Register\Core\Pdo\DbLayer;
use Register\Model\Installer;
use Register\Schema\SchemaManager;
use Register\Update\MaintenanceMode;
use Register\Update\ReleaseFile;
use Register\Update\ReleaseManifest;
use Register\Update\UpdateManager;
use Register\Update\UpdateStorage;
use Symfony\Component\Filesystem\Filesystem;

/** The updater must survive losing the request between any two durable states. */
final class UpdateRecoveryCest
{
    private string $site;

    private Container $container;

    private string $oldManifest;

    public function _before(\IntegrationTester $I): void
    {
        $this->site = sys_get_temp_dir() . '/register-upgrade-' . bin2hex(random_bytes(8)) . '/';
        mkdir($this->site . '_cache', 0700, true);
        mkdir($this->site . '_pictures', 0700);
        $this->container = $this->boot($I);
        $installer = new Installer($this->container->get(DbLayer::class));
        $installer->createTables();
        $installer->insertConfigData('Recovery test', 'reader@example.test', 'English');
        $installer->insertMainPage('Original', time());
        $this->container->get(SchemaManager::class)->ensureCurrent();
        $this->container->get(\PDO::class)->exec("UPDATE config SET value = '41' WHERE name = 'REGISTER_SCHEMA_GENERATION'");

        $this->oldManifest = $this->manifest(1, ['index.php' => 'old', 'obsolete.css' => 'retired'])->toJson();
        file_put_contents($this->site . 'index.php', 'old');
        file_put_contents($this->site . 'obsolete.css', 'retired');
        file_put_contents($this->site . 'register-release.json', $this->oldManifest);
        file_put_contents($this->site . '_pictures/keep.jpg', 'original media');
    }

    public function _after(): void
    {
        (new Filesystem())->remove($this->site);
    }

    public function failedBackupLeavesLiveFilesUntouchedAndAllowsRetry(\IntegrationTester $I): void
    {
        $id = $this->prepare($I, $this->fixtureArchive());
        $manager = $this->container->get(UpdateManager::class);
        // A regular file prevents creating a private directory even when CI runs as root.
        file_put_contents($this->site . 'backups', 'occupied');
        $I->expectThrowable(\RuntimeException::class, static fn(): array => $manager->apply($id));
        $I->assertSame('ready', $manager->status($id)['status']);
        $I->assertStringContainsString('pre-update backup failed', $manager->status($id)['message']);
        $I->assertFalse($this->container->get(MaintenanceMode::class)->active());
        $I->assertSame('old', file_get_contents($this->site . 'index.php'));
        $I->assertSame($this->oldManifest, file_get_contents($this->site . 'register-release.json'));
        $I->assertFileDoesNotExist($this->site . 'new.css');

        unlink($this->site . 'backups');
        $I->assertSame('files_switched', $manager->apply($id)['status']);
        $this->finish($I, $id);
    }

    public function failedMigrationKeepsSiteClosedUntilRetry(\IntegrationTester $I): void
    {
        $archive = getenv('REGISTER_TEST_RELEASE_ZIP');
        $id = $this->prepare($I, $archive === false ? $this->fixtureArchive() : $archive);
        $pdo = $this->container->get(\PDO::class);

        // Generation 42 repairs posts that were published with a future timestamp.
        $future = time() + 3600;
        $pdo->exec("INSERT INTO content (content_type, slug_scope, slug, title, excerpt, body,
            created_at, updated_at, published_at, published, revision)
            VALUES ('post', 'root', 'future', 'Future', '', 'Body', 1, 1, $future, 1, 1)");
        $pdo->exec("CREATE TRIGGER stop_upgrade BEFORE UPDATE OF value ON config
            WHEN NEW.name = 'REGISTER_SCHEMA_GENERATION' BEGIN SELECT RAISE(ABORT, 'migration interrupted'); END");
        $manager = $this->container->get(UpdateManager::class);
        $switched = $manager->apply($id);
        $I->assertSame('files_switched', $switched['status']);
        $I->assertFileDoesNotExist($this->site . 'obsolete.css');
        $I->assertSame($switched['release_id'], $manager->installedManifest()?->releaseId);
        $I->assertTrue($this->container->get(MaintenanceMode::class)->active());

        $backup = $this->site . 'backups/updates/' . $switched['backup'];
        $this->container->get(BackupEncryptor::class)->decryptFile($backup, $this->site . 'snapshot.zip');
        $zip = new \ZipArchive();
        $I->assertTrue($zip->open($this->site . 'snapshot.zip'));
        $I->assertTrue($zip->extractTo($this->site, 'database.sqlite'));

        $zip->close();
        $snapshot = new \PDO('sqlite:' . $this->site . 'database.sqlite');
        $I->assertSame('41', $I->grabScalar($snapshot, "SELECT value FROM config WHERE name = 'REGISTER_SCHEMA_GENERATION'"));
        $I->assertSame(1, $I->grabScalar($snapshot, "SELECT published FROM content WHERE slug = 'future'"));

        $this->container = $this->boot($I);
        $manager = $this->container->get(UpdateManager::class);
        $I->expectThrowable(\Register\Core\Pdo\DbLayerException::class, static fn() => $manager->finish($id));
        $I->assertSame('migration_failed', $manager->status($id)['status']);
        $I->assertStringContainsString('migration interrupted', $manager->status($id)['message']);
        $I->assertTrue($this->container->get(MaintenanceMode::class)->active());
        $I->assertSame(41, $this->container->get(SchemaManager::class)->currentGeneration());
        $I->assertDirectoryExists($this->container->get(UpdateStorage::class)->rollbackRoot($id));

        $pdo->exec('DROP TRIGGER stop_upgrade');
        $this->container = $this->boot($I);
        $this->finish($I, $id);
        $I->assertFileExists($backup);
        $I->assertSame(0, $I->grabScalar($pdo, "SELECT published FROM content WHERE slug = 'future'"));
        $I->assertSame($future, $I->grabScalar($pdo, "SELECT scheduled_at FROM content WHERE slug = 'future'"));
        $I->assertSame(2, $I->grabScalar($pdo, "SELECT revision FROM content WHERE slug = 'future'"));
    }

    public function interruptedFileSwitchRestoresJournalBeforeRetry(\IntegrationTester $I): void
    {
        $id = $this->prepare($I, $this->fixtureArchive());
        $manager = $this->container->get(UpdateManager::class);
        $manager->apply($id);

        $storage = $this->container->get(UpdateStorage::class);
        // Recreate the crash boundary immediately before the final manifest rename.
        $state = $storage->load($id);
        $state['status'] = 'applying_files';
        $storage->save($id, $state);
        file_put_contents($this->site . 'register-release.json', $this->oldManifest);
        $this->container = $this->boot($I);
        $manager = $this->container->get(UpdateManager::class);
        $I->assertSame('applying_files', $manager->recoverable()['status'] ?? null);
        $I->expectThrowable(\RuntimeException::class, static fn() => $manager->finish($id));
        $I->assertSame('ready', $manager->status($id)['status']);
        $I->assertFalse($this->container->get(MaintenanceMode::class)->active());
        $I->assertSame('old', file_get_contents($this->site . 'index.php'));
        $I->assertSame('retired', file_get_contents($this->site . 'obsolete.css'));
        $I->assertFileDoesNotExist($this->site . 'new.css');
        $I->assertDirectoryDoesNotExist($storage->rollbackRoot($id));
        $I->assertSame('files_switched', $manager->apply($id)['status']);
        $this->finish($I, $id);
        $I->assertSame('new', file_get_contents($this->site . 'index.php'));
    }

    private function finish(\IntegrationTester $I, string $id): void
    {
        $manager = $this->container->get(UpdateManager::class);
        $I->assertSame($id, $manager->recoverable()['id'] ?? null);
        $I->assertSame('complete', $manager->finish($id)['status']);
        $I->assertSame('complete', $manager->finish($id)['status']);
        $I->assertNull($manager->recoverable());
        $I->assertFalse($this->container->get(MaintenanceMode::class)->active());
        $I->assertSame(SchemaManager::CURRENT_GENERATION, $this->container->get(SchemaManager::class)->currentGeneration());
        $I->assertSame('original media', file_get_contents($this->site . '_pictures/keep.jpg'));

        $storage = $this->container->get(UpdateStorage::class);
        $I->assertDirectoryDoesNotExist($storage->stageRoot($id));
        $I->assertDirectoryDoesNotExist($storage->rollbackRoot($id));
        $I->assertFileDoesNotExist($storage->archivePath($id));
    }

    private function boot(\IntegrationTester $I): Container
    {
        return $I->createAdminApplication([
            'root_dir' => $this->site, 'public_root_dir' => $this->site,
            'db_type' => 'sqlite', 'db_name' => 'site.sqlite', 'p_connect' => false,
            'cache_dir' => $this->site . '_cache/', 'log_dir' => $this->site,
            'secret_config_file' => $this->site . 'config.secrets.php',
            'image_dir' => $this->site . '_pictures', 'backup_dir' => $this->site . 'backups',
        ])->container;
    }

    private function prepare(\IntegrationTester $I, string $archive): string
    {
        $manager = $this->container->get(UpdateManager::class);
        $file = new \SplFileObject($archive, 'rb');
        $size = $file->getSize();
        if ($size === false || $size === 0) {
            throw new \RuntimeException('Expected a non-empty release archive.');
        }

        $id = $manager->start(basename($archive), $size)['id'];
        $chunk = $this->site . 'chunk';
        $offset = 0;
        while ($offset < $size) {
            $bytes = $file->fread(UpdateStorage::CHUNK_BYTES);
            if ($bytes === false || $bytes === '') {
                throw new \RuntimeException('Short read from release archive.');
            }

            file_put_contents($chunk, $bytes);
            $state = $manager->append($id, $offset, $chunk);
            $offset += \strlen($bytes);
            $I->assertSame($offset, $state['received']);
        }

        $I->assertSame('ready', $manager->prepare($id)['status']);
        return $id;
    }

    private function fixtureArchive(): string
    {
        $path = $this->site . 'upgrade.zip';
        $zip = new PortableZipWriter($path);
        $files = ['index.php' => 'new', 'new.css' => 'styles'];
        $zip->addString(ReleaseManifest::ARCHIVE_PATH, $this->manifest(2, $files)->toJson(), time());
        foreach ($files as $name => $contents) {
            $zip->addString('public_html/' . $name, $contents, time());
        }

        $zip->close();
        return $path;
    }

    /** @param array<string, string> $contents */
    private function manifest(int $build, array $contents): ReleaseManifest
    {
        $files = [];
        foreach ($contents as $name => $data) {
            $files[] = new ReleaseFile(ReleaseFile::TARGET_ROOT, $name, \strlen($data), hash('sha256', $data));
        }

        return new ReleaseManifest(
            'recovery-' . $build, '1.0.' . $build, '1.0.0', 'edge', $build,
            '2026-01-01T00:00:00+00:00', str_repeat('a', 40), '8.3.0',
            41, $build === 1 ? 41 : SchemaManager::CURRENT_GENERATION, $files,
        );
    }
}
