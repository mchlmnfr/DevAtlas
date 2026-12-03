USE [central_db];
GO
-- Central DB V1.0: read-only, full metadata snapshot. SQL Server 2012 / compatibility 110.
-- Run in a fresh SSMS window. No persistent tables, procedures, data changes, or DDL.
-- Save the single result column WITHOUT headers, one row per line, as a text file.
-- SSMS Results to Text: disable column headers; maximum column width >= 2200.
-- Alternatively use grid, select all data cells, Copy (not Copy with Headers), paste into a text file.
SET NOCOUNT ON;
SET XACT_ABORT ON;
SET CONCAT_NULL_YIELDS_NULL ON;
IF @@TRANCOUNT <> 0
BEGIN
    ;THROW 52100, 'Run export in a fresh session without an open transaction.', 1;
END;
SET IMPLICIT_TRANSACTIONS OFF;
SET LOCK_TIMEOUT 15000;
SET TRANSACTION ISOLATION LEVEL SERIALIZABLE;

DECLARE @SnapshotID uniqueidentifier = NEWID();
DECLARE @CapturedUTC datetime2(3);
DECLARE @Json varchar(max);
DECLARE @Array varchar(max);
DECLARE @Counts varchar(max) = '{';
DECLARE @ChunkSize int = 2000;
DECLARE @MaxBytes int = 16777216;
DECLARE @RecordTotal bigint = 0;
DECLARE @TableCount bigint;

BEGIN TRY
    BEGIN TRANSACTION;
    SET @CapturedUTC = SYSUTCDATETIME();
    IF OBJECT_ID(N'dbo.consol_data', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Source_database_tbl', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Source_tbl', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Source_column_tbl', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Report_tbl', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Report_Column_tbl', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Report_Column_Mapping_tbl', N'U') IS NULL
       OR OBJECT_ID(N'dbo.Report_vw', N'V') IS NULL
    BEGIN
        ;THROW 52101, 'Approved V1.0 tables and Report_vw are required.', 1;
    END;
    -- Each table is read under shared locks held to transaction end.
    -- Free text is UTF-16LE hexadecimal, keeping the JSON ASCII and preserving NULL vs empty.
    SET @Json = CONVERT(varchar(max), '{"format":"central-db-metadata","version":1,"database":"central_db","text_encoding":"utf16le-hex","snapshot_id":"')
        + CONVERT(varchar(36), @SnapshotID)
        + '","captured_at_utc":"' + CONVERT(varchar(23), @CapturedUTC, 126) + 'Z","tables":{';

    -- consol_data
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"ReportCode":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[ReportCode])), 2) + '"', 'null')
            + ',"SMFCode":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[SMFCode])), 2) + '"', 'null')
            + ',"ReportName":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[ReportName])), 2) + '"', 'null')
            + ',"TableName":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[TableName])), 2) + '"', 'null')
            + ',"Recipient":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Recipient])), 2) + '"', 'null')
            + ',"Department":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Department])), 2) + '"', 'null')
            + ',"GroupCode":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[GroupCode])), 2) + '"', 'null')
            + ',"Frequency":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Frequency])), 2) + '"', 'null')
            + ',"Schedule":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Schedule])), 2) + '"', 'null')
            + ',"Fields":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Fields])), 2) + '"', 'null')
            + ',"SourceSystem":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[SourceSystem])), 2) + '"', 'null')
            + ',"Remarks":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Remarks])), 2) + '"', 'null')
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[consol_data] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[ReportCode]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + '"consol_data":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[consol_data];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + '"consol_data":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Source_database_tbl
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Source_DB_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_DB_Code])), 2) + '"', 'null')
            + ',"Schema_Name":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Schema_Name])), 2) + '"', 'null')
            + ',"Is_Active":' + CASE WHEN x.[Is_Active] = 1 THEN 'true' ELSE 'false' END
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[Source_database_tbl] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[Source_DB_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Source_database_tbl":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Source_database_tbl];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Source_database_tbl":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Source_tbl
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Source_DB_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_DB_Code])), 2) + '"', 'null')
            + ',"Source_Table_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Table_Code])), 2) + '"', 'null')
            + ',"Source_Table_Name":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Table_Name])), 2) + '"', 'null')
            + ',"Is_Active":' + CASE WHEN x.[Is_Active] = 1 THEN 'true' ELSE 'false' END
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[Source_tbl] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[Source_Table_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Source_tbl":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Source_tbl];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Source_tbl":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Source_column_tbl
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Source_Table_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Table_Code])), 2) + '"', 'null')
            + ',"Source_Column_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Column_Code])), 2) + '"', 'null')
            + ',"Source_Column_Name":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Column_Name])), 2) + '"', 'null')
            + ',"Is_Active":' + CASE WHEN x.[Is_Active] = 1 THEN 'true' ELSE 'false' END
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[Source_column_tbl] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[Source_Column_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Source_column_tbl":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Source_column_tbl];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Source_column_tbl":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Report_tbl
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Report_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Code])), 2) + '"', 'null')
            + ',"Report_Table_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Table_Code])), 2) + '"', 'null')
            + ',"Table_Name":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Table_Name])), 2) + '"', 'null')
            + ',"Is_Active":' + CASE WHEN x.[Is_Active] = 1 THEN 'true' ELSE 'false' END
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[Report_tbl] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[Report_Table_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Report_tbl":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Report_tbl];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Report_tbl":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Report_Column_tbl
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Report_Table_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Table_Code])), 2) + '"', 'null')
            + ',"Report_Column_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Column_Code])), 2) + '"', 'null')
            + ',"Report_Column_Name":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Column_Name])), 2) + '"', 'null')
            + ',"Is_Active":' + CASE WHEN x.[Is_Active] = 1 THEN 'true' ELSE 'false' END
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[Report_Column_tbl] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[Report_Column_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Report_Column_tbl":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Report_Column_tbl];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Report_Column_tbl":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Report_Column_Mapping_tbl
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Report_Column_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Column_Code])), 2) + '"', 'null')
            + ',"Source_Column_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Column_Code])), 2) + '"', 'null')
            + ',"Is_Active":' + CASE WHEN x.[Is_Active] = 1 THEN 'true' ELSE 'false' END
            + ',"InsertedAt":' + '"' + CONVERT(varchar(23), x.[InsertedAt], 126) + '"'
            + '}'
        FROM dbo.[Report_Column_Mapping_tbl] AS x WITH (TABLOCK, HOLDLOCK)
        ORDER BY x.[Report_Column_Code], x.[Source_Column_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Report_Column_Mapping_tbl":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Report_Column_Mapping_tbl];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Report_Column_Mapping_tbl":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    -- Report_vw
    SELECT @Array = COALESCE(STUFF((
        SELECT CONVERT(varchar(max), ',{')
            + '"Report_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Code])), 2) + '"', 'null')
            + ',"Report_Table_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Table_Code])), 2) + '"', 'null')
            + ',"Report_Column_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Report_Column_Code])), 2) + '"', 'null')
            + ',"Source_DB_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_DB_Code])), 2) + '"', 'null')
            + ',"Source_Table_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Table_Code])), 2) + '"', 'null')
            + ',"Source_Column_Code":' + COALESCE('"' + CONVERT(varchar(max), CONVERT(varbinary(max), CONVERT(nvarchar(max), x.[Source_Column_Code])), 2) + '"', 'null')
            + '}'
        FROM dbo.[Report_vw] AS x
        ORDER BY x.[Report_Column_Code], x.[Source_Column_Code]
        FOR XML PATH(''), TYPE
    ).value('.', 'varchar(max)'), 1, 1, ''), '');
    SET @Json = @Json + ',"Report_vw":[' + @Array + ']';
    SELECT @TableCount = COUNT_BIG(*) FROM dbo.[Report_vw];
    SET @RecordTotal = @RecordTotal + @TableCount;
    IF @RecordTotal > 50000
    BEGIN
        ;THROW 52103, 'Snapshot exceeds 50000 rows; use a reviewed larger export limit.', 1;
    END;
    SET @Counts = @Counts + ',"Report_vw":' + CONVERT(varchar(20), @TableCount);
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;

    SET @Json = @Json + '},"counts":' + @Counts + '}}';
    IF DATALENGTH(@Json) > @MaxBytes
    BEGIN
        ;THROW 52102, 'Snapshot exceeds 16 MiB; use a reviewed larger export limit.', 1;
    END;
    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    SET LOCK_TIMEOUT -1;
    THROW;
END CATCH;
SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
SET LOCK_TIMEOUT -1;

-- Numbered ASCII chunks, each <= 2000 payload bytes, with per-chunk SHA-256.
-- SQL Server 2012 HASHBYTES accepts inputs <= 8000 bytes; each chunk is safely below that.
-- Output ONLY after the read transaction has completed successfully.
DECLARE @TotalChunks int = CONVERT(int, (DATALENGTH(@Json) + @ChunkSize - 1) / @ChunkSize);
;WITH ChunkNumbers AS
(
    SELECT CONVERT(int, 1) AS ChunkID
    UNION ALL
    SELECT ChunkID + 1 FROM ChunkNumbers WHERE ChunkID < @TotalChunks
)
SELECT CONVERT(varchar(2200), 'CDB1|' + f.FramePrefix
    + CONVERT(varchar(64), HASHBYTES('SHA2_256', f.FramePrefix + c.ChunkText), 2) + '|'
    + c.ChunkText) AS [SnapshotChunk]
FROM ChunkNumbers AS n
CROSS APPLY (SELECT CONVERT(varchar(2000), SUBSTRING(@Json, (n.ChunkID - 1) * @ChunkSize + 1, @ChunkSize)) AS ChunkText) AS c
CROSS APPLY (SELECT CONVERT(varchar(36), @SnapshotID) + '|'
    + RIGHT('00000000' + CONVERT(varchar(8), n.ChunkID), 8) + '|'
    + RIGHT('00000000' + CONVERT(varchar(8), @TotalChunks), 8) + '|' AS FramePrefix) AS f
ORDER BY n.ChunkID
OPTION (MAXRECURSION 0);
GO
