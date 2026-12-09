<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bestellungen von vor Version20261209101037 kennen ihr Gateway nicht.
 * Bis dahin gab es nur das Test-Gateway (Referenz "test_…") und PAYONE.
 */
final class Version20261209153000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ISP.Lanyard: payment gateway for orders placed before it was stored';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on "mysql".');

        $this->addSql("UPDATE isp_lanyard_domain_model_order SET paymentgateway = 'test' WHERE paymentgateway IS NULL AND paymentreference LIKE 'test\\_%'");
        $this->addSql("UPDATE isp_lanyard_domain_model_order SET paymentgateway = 'payone' WHERE paymentgateway IS NULL AND paymentreference IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        // Nicht umkehrbar ohne Verlust: Welche Werte nachgetragen wurden,
        // ist nicht mehr zu unterscheiden. Die Spalte bleibt gefüllt.
    }
}
