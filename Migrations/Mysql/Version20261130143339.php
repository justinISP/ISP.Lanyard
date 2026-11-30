<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130143339 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ISP.Lanyard: scanner accesses, devices and check-ins for the scan app';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on "mysql".');

        $this->addSql('CREATE TABLE isp_lanyard_domain_model_checkin (persistence_object_identifier VARCHAR(40) NOT NULL, ticket VARCHAR(40) NOT NULL, eventday VARCHAR(40) NOT NULL, device VARCHAR(40) DEFAULT NULL, devicename VARCHAR(100) NOT NULL, scanid VARCHAR(64) NOT NULL, scannedat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', recordedat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_DC45A5C97A0ADA3 (ticket), INDEX IDX_DC45A5CF216042B (eventday), INDEX IDX_DC45A5C92FB68E (device), UNIQUE INDEX UNIQ_DC45A5C97A0ADA3F216042B (ticket, eventday), UNIQUE INDEX UNIQ_DC45A5CDDD5D0B2 (scanid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE isp_lanyard_domain_model_scanneraccess (persistence_object_identifier VARCHAR(40) NOT NULL, name VARCHAR(255) NOT NULL, passwordhash VARCHAR(255) NOT NULL, active TINYINT(1) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE isp_lanyard_domain_model_scanneraccess_events_join (lanyard_scanneraccess VARCHAR(40) NOT NULL, lanyard_event VARCHAR(40) NOT NULL, INDEX IDX_F9F851AC42F75272 (lanyard_scanneraccess), INDEX IDX_F9F851ACFAF43A48 (lanyard_event), PRIMARY KEY(lanyard_scanneraccess, lanyard_event)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE isp_lanyard_domain_model_scannerdevice (persistence_object_identifier VARCHAR(40) NOT NULL, access VARCHAR(40) NOT NULL, name VARCHAR(100) NOT NULL, tokenhash VARCHAR(64) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', lastseenat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', blockedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_CCC31F366692B54 (access), UNIQUE INDEX UNIQ_CCC31F3645FBC61E (tokenhash), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_checkin ADD CONSTRAINT FK_DC45A5C97A0ADA3 FOREIGN KEY (ticket) REFERENCES isp_lanyard_domain_model_ticket (persistence_object_identifier) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_checkin ADD CONSTRAINT FK_DC45A5CF216042B FOREIGN KEY (eventday) REFERENCES isp_lanyard_domain_model_eventday (persistence_object_identifier) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_checkin ADD CONSTRAINT FK_DC45A5C92FB68E FOREIGN KEY (device) REFERENCES isp_lanyard_domain_model_scannerdevice (persistence_object_identifier) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_scanneraccess_events_join ADD CONSTRAINT FK_F9F851AC42F75272 FOREIGN KEY (lanyard_scanneraccess) REFERENCES isp_lanyard_domain_model_scanneraccess (persistence_object_identifier) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_scanneraccess_events_join ADD CONSTRAINT FK_F9F851ACFAF43A48 FOREIGN KEY (lanyard_event) REFERENCES isp_lanyard_domain_model_event (persistence_object_identifier) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_scannerdevice ADD CONSTRAINT FK_CCC31F366692B54 FOREIGN KEY (access) REFERENCES isp_lanyard_domain_model_scanneraccess (persistence_object_identifier) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on "mysql".');

        $this->addSql('ALTER TABLE isp_lanyard_domain_model_scanneraccess_events_join DROP FOREIGN KEY FK_F9F851AC42F75272');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_scannerdevice DROP FOREIGN KEY FK_CCC31F366692B54');
        $this->addSql('ALTER TABLE isp_lanyard_domain_model_checkin DROP FOREIGN KEY FK_DC45A5C92FB68E');
        $this->addSql('DROP TABLE isp_lanyard_domain_model_checkin');
        $this->addSql('DROP TABLE isp_lanyard_domain_model_scanneraccess');
        $this->addSql('DROP TABLE isp_lanyard_domain_model_scanneraccess_events_join');
        $this->addSql('DROP TABLE isp_lanyard_domain_model_scannerdevice');
    }
}
