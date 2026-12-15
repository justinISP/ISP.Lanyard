<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215145424 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ISP.Lanyard: invoices, invoice number sequences, billing address on order';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on "mysql".');

        $this->addSql('CREATE TABLE isp_lanyard_domain_model_invoice (persistence_object_identifier VARCHAR(40) NOT NULL, lanyard_order VARCHAR(40) DEFAULT NULL, cancelledinvoice VARCHAR(40) DEFAULT NULL, number VARCHAR(50) NOT NULL, type VARCHAR(20) NOT NULL, issuedat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', currency VARCHAR(3) NOT NULL, totalgross INT NOT NULL, totalnet INT NOT NULL, totaltax INT NOT NULL, taxrate INT NOT NULL, data LONGTEXT NOT NULL COMMENT \'(DC2Type:json)\', INDEX IDX_7CC251893473A377 (lanyard_order), INDEX IDX_7CC251899D30D99B (cancelledinvoice), UNIQUE INDEX UNIQ_7CC2518996901F54 (number), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE isp_lanyard_domain_model_invoicesequence (persistence_object_identifier VARCHAR(40) NOT NULL, prefix VARCHAR(40) NOT NULL, lastnumber INT NOT NULL, UNIQUE INDEX UNIQ_FB5219A893B1868E (prefix), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_invoice ADD CONSTRAINT FK_7CC251893473A377 FOREIGN KEY (lanyard_order) REFERENCES isp_lanyard_domain_model_order (persistence_object_identifier) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_invoice ADD CONSTRAINT FK_7CC251899D30D99B FOREIGN KEY (cancelledinvoice) REFERENCES isp_lanyard_domain_model_invoice (persistence_object_identifier) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_order ADD street VARCHAR(255) DEFAULT NULL, ADD postalcode VARCHAR(20) DEFAULT NULL, ADD city VARCHAR(100) DEFAULT NULL, ADD country VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on "mysql".');

        $this->addSql('ALTER TABLE isp_lanyard_domain_model_invoice DROP FOREIGN KEY FK_7CC251899D30D99B');
        $this->addSql('DROP TABLE isp_lanyard_domain_model_invoice');
        $this->addSql('DROP TABLE isp_lanyard_domain_model_invoicesequence');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_order DROP street, DROP postalcode, DROP city, DROP country');
    }
}
