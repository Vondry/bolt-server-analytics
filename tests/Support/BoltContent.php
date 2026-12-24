<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Support;

use Bolt\Event\Listener\FieldDiscriminatorListener;
use Bolt\Event\Listener\TranslatableListener;
use Bolt\Locale\LocaleProviderInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Bolt's own entities on an in-memory SQLite database, for what only shows with real records.
 */
final class BoltContent
{
    public readonly EntityManager $em;
    private int $fields = 0;

    public function __construct()
    {
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/vendor/bolt/core/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        $config->setProxyDir(sys_get_temp_dir());
        $config->setProxyNamespace('RequestAnalyticsTestProxies');

        $this->em = new EntityManager(DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $config), $config);
        $locales = new class() implements LocaleProviderInterface {
            public function provideCurrentLocale(): string
            {
                return 'en';
            }

            public function provideFallbackLocale(): string
            {
                return 'en';
            }
        };
        $events = $this->em->getEventManager();
        $events->addEventListener([Events::loadClassMetadata], new FieldDiscriminatorListener($this->em));
        $events->addEventListener([Events::loadClassMetadata, Events::postLoad, Events::prePersist], new TranslatableListener($locales, 'EAGER', 'EAGER'));

        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->getConnection()
            ->insert('user', [
                'id' => 1,
                'display_name' => 'Editor',
                'username' => 'editor',
                'email' => 'editor@example.org',
                'password' => 'x',
                'roles' => '[]',
                'status' => 'enabled',
            ]);
    }

    /**
     * Records with a title, a slug and a text in two languages, ids from $from on.
     */
    public function records(string $contentType, int $from, int $count, string $status = 'published', string $text = 'Text'): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        for ($id = $from; $id < $from + $count; ++$id) {
            $connection->insert('content', [
                'id' => $id,
                'author_id' => 1,
                'content_type' => $contentType,
                'status' => $status,
                'created_at' => '2026-01-01 00:00:00',
                'modified_at' => '2026-01-01 00:00:00',
                'published_at' => '2026-01-01 00:00:00',
            ]);
            foreach ([
                'title' => 'text',
                'slug' => 'slug',
                'body' => 'html',
            ] as $name => $type) {
                $connection->insert('field', [
                    'id' => ++$this->fields,
                    'content_id' => $id,
                    'name' => $name,
                    'sortorder' => $this->fields,
                    'type' => $type,
                ]);
                foreach (['en', 'nl'] as $locale) {
                    $connection->insert('field_translation', [
                        'translatable_id' => $this->fields,
                        'value' => json_encode([$name === 'body' ? $text : $name . '-' . $id], JSON_THROW_ON_ERROR),
                        'locale' => $locale,
                    ]);
                }
            }
        }
        $connection->commit();
    }
}
