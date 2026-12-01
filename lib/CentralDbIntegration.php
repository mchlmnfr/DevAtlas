<?php
/** Report Designer depends on this transport boundary, never on a SQLSRV driver. */
interface CentralDbIntegration
{
    public function Registration(array $document, array $export): string;
    public function Snapshot(array $export): string;
    public function ReadResult(string $content): array;
}
