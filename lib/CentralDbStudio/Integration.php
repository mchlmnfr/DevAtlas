<?php
declare(strict_types=1);
namespace DevAtlas\CentralDbStudio;

/** The designer depends on this boundary; offline file exchange is the V1 implementation. */
interface Integration
{
    public function ParseSnapshot(string $bytes): array;
    public function RegistrationSql(string $reportCode, array $rows, bool $commit, array $context): string;
}

final class OfflineExchange implements Integration
{
    public function ParseSnapshot(string $bytes): array { return SnapshotImporter::Parse($bytes); }
    public function RegistrationSql(string $reportCode, array $rows, bool $commit, array $context): string
    {
        return SqlGenerator::Generate($reportCode, $rows, $commit, $context);
    }
}
