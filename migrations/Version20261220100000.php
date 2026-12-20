<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 0 of docs/internal/mcp-plan.md (phase 5 of rest-api-plan.md): OAuth 2, the applications a
 * member allows to act for them, and what the authorization server issues them.
 */
final class Version20261220100000 extends AbstractMigration
{
    private const string CONDITION = "workspace_id = NULLIF(current_setting('app.workspace_id', true), '')::uuid OR current_setting('app.system', true) = 'on'";

    private const array TABLES = ['oauth_client', 'oauth_auth_code', 'oauth_access_token', 'oauth_refresh_token'];

    public function getDescription(): string
    {
        return 'OAuth 2: applications, authorization codes, access and refresh tokens';
    }

    public function up(Schema $schema): void
    {
        // An application: registered by an admin, registered by itself (RFC 7591), or known by the
        // URL of its metadata document (its client_id). A secret is kept as its SHA-256 only. A
        // revoked one stays, for the history that names it.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.oauth_client (
                id UUID NOT NULL,
                workspace_id UUID NOT NULL,
                client_id VARCHAR(255) NOT NULL,
                name VARCHAR(100) NOT NULL,
                kind VARCHAR(16) NOT NULL,
                redirect_uris JSONB NOT NULL,
                secret_hash VARCHAR(64) DEFAULT NULL,
                created_by VARCHAR(180) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                metadata_fetched_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                last_used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_client_client_id ON core.oauth_client (workspace_id, client_id)');
        // The codes are league/oauth2-server's encrypted payloads: their ids only, to refuse a
        // second use.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.oauth_auth_code (
                id VARCHAR(100) NOT NULL,
                workspace_id UUID NOT NULL,
                client UUID NOT NULL,
                member VARCHAR(180) NOT NULL,
                expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        // An access token is opaque (mdo_<id>): kept as the SHA-256 of its id, as a key's secret.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.oauth_access_token (
                token_hash VARCHAR(64) NOT NULL,
                workspace_id UUID NOT NULL,
                client UUID NOT NULL,
                member VARCHAR(180) NOT NULL,
                scopes JSONB NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (token_hash)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_access_token_member ON core.oauth_access_token (workspace_id, member, client)');
        // A refresh token is an encrypted payload too: its id, no credential alone.
        $this->addSql(<<<'SQL'
            CREATE TABLE core.oauth_refresh_token (
                id VARCHAR(100) NOT NULL,
                workspace_id UUID NOT NULL,
                client UUID NOT NULL,
                member VARCHAR(180) NOT NULL,
                access_token_hash VARCHAR(64) NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_oauth_refresh_token_member ON core.oauth_refresh_token (workspace_id, member, client)');

        foreach (['oauth_auth_code', 'oauth_access_token', 'oauth_refresh_token'] as $table) {
            $this->addSql(\sprintf('ALTER TABLE core.%1$s ADD CONSTRAINT fk_%1$s_client FOREIGN KEY (client) REFERENCES core.oauth_client (id) ON DELETE CASCADE', $table));
        }
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE core.%1$s ADD CONSTRAINT fk_%1$s_workspace FOREIGN KEY (workspace_id) REFERENCES core.workspace (id) ON DELETE CASCADE', $table));
            $this->addSql(\sprintf('CREATE TRIGGER set_workspace_id BEFORE INSERT ON core.%s FOR EACH ROW EXECUTE FUNCTION core.set_workspace_id()', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE core.%s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('CREATE POLICY workspace_isolation ON core.%1$s USING (%2$s) WITH CHECK (%2$s)', $table, self::CONDITION));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $this->addSql(\sprintf('DROP TABLE core.%s', $table));
        }
    }
}
