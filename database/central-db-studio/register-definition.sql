USE [central_db];
GO
SET NOCOUNT ON;
SET XACT_ABORT ON;
SET IMPLICIT_TRANSACTIONS OFF;

-- Central DB approved V1.0: register metadata only, no DDL or business rows.
-- SQL Server 2012. Run the ENTIRE batch in a fresh SSMS window.
IF @@TRANCOUNT <> 0
BEGIN
    ;THROW 52000, 'Run this script without an open transaction.', 1;
END;

-- SECTION 1: EDIT INPUT ONLY. Keep rollback mode until reviewed.
DECLARE @CommitChanges BIT = 0;
DECLARE @ReportCodeInput NVARCHAR(4000) = NULL;
DECLARE @Input TABLE
(
    InputRowID INT IDENTITY(1,1) PRIMARY KEY,
    ReportTable NVARCHAR(MAX) NOT NULL,
    ReportColumn NVARCHAR(MAX) NULL,
    SourceSchema NVARCHAR(MAX) NULL,
    SourceTable NVARCHAR(MAX) NULL,
    SourceColumn NVARCHAR(MAX) NULL
);
-- Uncomment/edit this block. Use one row per source dependency.
-- NULL for all three source fields = register an unmapped report column.
-- NULL for report column AND all source fields = register a logical table only.
/*
INSERT @Input (ReportTable, ReportColumn, SourceSchema, SourceTable, SourceColumn)
VALUES
    (N'LOAN_BALANCE', N'ACCOUNT_NO', N'DEMO_SCHEMA', N'ACCOUNTS', N'ACCOUNT_NO'),
    (N'LOAN_BALANCE', N'BALANCE', N'DEMO_SCHEMA', N'ACCOUNTS', N'PRINCIPAL'),
    (N'LOAN_BALANCE', N'BALANCE', N'DEMO_SCHEMA', N'ACCOUNTS', N'INTEREST'),
    (N'LOAN_BALANCE', N'AS_OF_DATE', NULL, NULL, NULL);
*/

-- SECTION 2: REGISTRATION ENGINE. Do not edit for normal use.
IF @CommitChanges IS NULL
BEGIN
    ;THROW 52002, 'CommitChanges must be 0 or 1.', 1;
END;
IF @ReportCodeInput IS NULL OR DATALENGTH(@ReportCodeInput) <> 24
   OR @ReportCodeInput COLLATE Latin1_General_100_BIN2 NOT LIKE N'RPT-[0-9][0-9][0-9][0-9]-[0-9][0-9][0-9]'
BEGIN
    ;THROW 52003, 'Specify an existing master ReportCode in Section 1.', 1;
END;
IF NOT EXISTS (SELECT 1 FROM @Input)
BEGIN
    ;THROW 52004, 'Add at least one input row in Section 1.', 1;
END;
-- Normalize surrounding ASCII spaces, matching the registry triggers.
UPDATE @Input SET ReportTable = LTRIM(RTRIM(ReportTable)),
    ReportColumn = LTRIM(RTRIM(ReportColumn)),
    SourceSchema = LTRIM(RTRIM(SourceSchema)),
    SourceTable = LTRIM(RTRIM(SourceTable)),
    SourceColumn = LTRIM(RTRIM(SourceColumn));
DECLARE @BadLine INT;
SELECT @BadLine = MIN(InputRowID) FROM @Input
WHERE LEN(ReportTable) = 0 OR DATALENGTH(ReportTable) > 256
   OR (ReportColumn IS NOT NULL AND (LEN(ReportColumn) = 0 OR DATALENGTH(ReportColumn) > 256))
   OR (SourceSchema IS NOT NULL AND (LEN(SourceSchema) = 0 OR DATALENGTH(SourceSchema) > 256))
   OR (SourceTable IS NOT NULL AND (LEN(SourceTable) = 0 OR DATALENGTH(SourceTable) > 256))
   OR (SourceColumn IS NOT NULL AND (LEN(SourceColumn) = 0 OR DATALENGTH(SourceColumn) > 256))
   OR NOT ((SourceSchema IS NULL AND SourceTable IS NULL AND SourceColumn IS NULL)
        OR (SourceSchema IS NOT NULL AND SourceTable IS NOT NULL AND SourceColumn IS NOT NULL AND ReportColumn IS NOT NULL));
DECLARE @Message NVARCHAR(2048);
IF @BadLine IS NOT NULL
BEGIN
    SET @Message = N'Invalid names or incomplete source path at input line ' + CONVERT(NVARCHAR(12), @BadLine) + N'. Names must be 1-128 UTF-16 code units; use NULL for absent fields.';
    ;THROW 52005, @Message, 1;
END;
IF OBJECT_ID(N'dbo.consol_data', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Report_tbl', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Report_Column_tbl', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Source_database_tbl', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Source_tbl', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Source_column_tbl', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Report_Column_Mapping_tbl', N'U') IS NULL
   OR OBJECT_ID(N'dbo.Report_vw', N'V') IS NULL
BEGIN
    ;THROW 52006, 'Install the approved V1.0 registry tables and Report_vw first.', 1;
END;
DECLARE @ReportCode VARCHAR(12) = CONVERT(VARCHAR(12), @ReportCodeInput);
DECLARE @ReportName NVARCHAR(500), @PhysicalTable SYSNAME;
DECLARE @Execution_ID UNIQUEIDENTIFIER = NEWID();
DECLARE @Results TABLE
(
    InputRowID INT PRIMARY KEY,
    Report_Code VARCHAR(12) NOT NULL,
    Report_Table_Code VARCHAR(12) NOT NULL,
    Report_Column_Code VARCHAR(12) NULL,
    Source_DB_Code VARCHAR(12) NULL,
    Source_Table_Code VARCHAR(12) NULL,
    Source_Column_Code VARCHAR(12) NULL,
    ReportTableAction VARCHAR(16) NOT NULL,
    ReportColumnAction VARCHAR(16) NOT NULL,
    SchemaAction VARCHAR(16) NOT NULL,
    SourceTableAction VARCHAR(16) NOT NULL,
    SourceColumnAction VARCHAR(16) NOT NULL,
    MappingAction VARCHAR(16) NOT NULL
);
DECLARE @Line INT = NULL, @LockResult INT, @Active BIT;
DECLARE @RT NVARCHAR(128), @RC NVARCHAR(128), @SS NVARCHAR(128), @ST NVARCHAR(128), @SC NVARCHAR(128);
DECLARE @RTC VARCHAR(12), @RCC VARCHAR(12), @SBD VARCHAR(12), @STC VARCHAR(12), @SCC VARCHAR(12);
DECLARE @RA VARCHAR(16), @CA VARCHAR(16), @DA VARCHAR(16), @TA VARCHAR(16), @SA VARCHAR(16), @MA VARCHAR(16);
DECLARE @Stage NVARCHAR(100) = N'Preflight';
DECLARE @ViewRows TABLE (Report_Code VARCHAR(12), Report_Table_Code VARCHAR(12), Report_Column_Code VARCHAR(12), Source_DB_Code VARCHAR(12), Source_Table_Code VARCHAR(12), Source_Column_Code VARCHAR(12), PRIMARY KEY (Report_Column_Code, Source_Column_Code));
BEGIN TRY
    BEGIN TRANSACTION;
    -- Serialize generated registration batches; existing triggers keep their own locks.
    EXEC @LockResult = sys.sp_getapplock @Resource = N'central_db_v1_registration_batch',
        @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 10000;
    IF @LockResult < 0
    BEGIN
        ;THROW 52007, 'Another registration batch is running. Retry later.', 1;
    END;
    IF (SELECT COUNT(*) FROM sys.triggers WHERE is_disabled = 0 AND
        ((parent_id = OBJECT_ID(N'dbo.Source_database_tbl') AND name IN (N'trg_Source_database_tbl_AutoCode', N'trg_Source_database_tbl_Protect')) OR
         (parent_id = OBJECT_ID(N'dbo.Source_tbl') AND name IN (N'trg_Source_tbl_AutoCode', N'trg_Source_tbl_Protect')) OR
         (parent_id = OBJECT_ID(N'dbo.Source_column_tbl') AND name IN (N'trg_Source_column_tbl_AutoCode', N'trg_Source_column_tbl_Protect')) OR
         (parent_id = OBJECT_ID(N'dbo.Report_tbl') AND name IN (N'trg_Report_tbl_AutoCode', N'trg_Report_tbl_Protect')) OR
         (parent_id = OBJECT_ID(N'dbo.Report_Column_tbl') AND name IN (N'trg_Report_Column_tbl_AutoCode', N'trg_Report_Column_tbl_Protect')))) <> 10
    BEGIN
        ;THROW 52008, 'Approved registry triggers are missing or disabled.', 1;
    END;
    IF (SELECT COUNT(*) FROM sys.foreign_keys WHERE is_disabled = 0 AND is_not_trusted = 0 AND
        ((name = N'FK_Source_tbl_Source_database_tbl' AND parent_object_id = OBJECT_ID(N'dbo.Source_tbl') AND referenced_object_id = OBJECT_ID(N'dbo.Source_database_tbl')) OR
         (name = N'FK_Source_column_tbl_Source_tbl' AND parent_object_id = OBJECT_ID(N'dbo.Source_column_tbl') AND referenced_object_id = OBJECT_ID(N'dbo.Source_tbl')) OR
         (name = N'FK_Report_tbl_consol_data' AND parent_object_id = OBJECT_ID(N'dbo.Report_tbl') AND referenced_object_id = OBJECT_ID(N'dbo.consol_data')) OR
         (name = N'FK_Report_Column_tbl_Report_tbl' AND parent_object_id = OBJECT_ID(N'dbo.Report_Column_tbl') AND referenced_object_id = OBJECT_ID(N'dbo.Report_tbl')) OR
         (name = N'FK_Report_Column_Mapping_tbl_Report_Column' AND parent_object_id = OBJECT_ID(N'dbo.Report_Column_Mapping_tbl') AND referenced_object_id = OBJECT_ID(N'dbo.Report_Column_tbl')) OR
         (name = N'FK_Report_Column_Mapping_tbl_Source_Column' AND parent_object_id = OBJECT_ID(N'dbo.Report_Column_Mapping_tbl') AND referenced_object_id = OBJECT_ID(N'dbo.Source_column_tbl')))) <> 6
    BEGIN
        ;THROW 52009, 'Expected trusted foreign keys are missing or disabled.', 1;
    END;
    SELECT @ReportName = ReportName, @PhysicalTable = TableName
    FROM dbo.consol_data WITH (UPDLOCK, HOLDLOCK) WHERE ReportCode = @ReportCode;
    IF @ReportName IS NULL
    BEGIN
        ;THROW 52010, 'Master report does not exist. Register it separately in consol_data.', 1;
    END;
    SET @Line = 1;
    WHILE @Line <= (SELECT MAX(InputRowID) FROM @Input)
    BEGIN
        SELECT @RT = ReportTable, @RC = ReportColumn, @SS = SourceSchema, @ST = SourceTable, @SC = SourceColumn FROM @Input WHERE InputRowID = @Line;
        SELECT @RTC = NULL, @RCC = NULL, @SBD = NULL, @STC = NULL, @SCC = NULL,
               @RA = 'NOT_REQUESTED', @CA = 'NOT_REQUESTED', @DA = 'NOT_REQUESTED', @TA = 'NOT_REQUESTED', @SA = 'NOT_REQUESTED', @MA = 'NOT_REQUESTED';
        SET @Stage = N'Report table';
        SET @Active = NULL;
        SELECT @RTC = Report_Table_Code, @Active = Is_Active FROM dbo.Report_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Report_Code = @ReportCode AND Table_Name = @RT;
        IF @RTC IS NULL
        BEGIN
            INSERT dbo.Report_tbl (Report_Code, Table_Name) VALUES (@ReportCode, @RT);
            SELECT @RTC = Report_Table_Code, @Active = Is_Active FROM dbo.Report_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Report_Code = @ReportCode AND Table_Name = @RT;
            SET @RA = 'CREATED';
        END
        ELSE SET @RA = 'REUSED';
        IF @RTC IS NULL OR ISNULL(@Active, 0) <> 1
        BEGIN
            SET @Message = N'Report table is inactive or could not be resolved. Review input line ' + CONVERT(NVARCHAR(12), @Line) + N'. No automatic reactivation.';
            ;THROW 52011, @Message, 1;
        END;
        IF @RC IS NOT NULL
        BEGIN
            SET @Stage = N'Report column';
            SET @Active = NULL;
            SELECT @RCC = Report_Column_Code, @Active = Is_Active FROM dbo.Report_Column_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Report_Table_Code = @RTC AND Report_Column_Name = @RC;
            IF @RCC IS NULL
            BEGIN
                INSERT dbo.Report_Column_tbl (Report_Table_Code, Report_Column_Name) VALUES (@RTC, @RC);
                SELECT @RCC = Report_Column_Code, @Active = Is_Active FROM dbo.Report_Column_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Report_Table_Code = @RTC AND Report_Column_Name = @RC;
                SET @CA = 'CREATED';
            END
            ELSE SET @CA = 'REUSED';
            IF @RCC IS NULL OR ISNULL(@Active, 0) <> 1
            BEGIN
                SET @Message = N'Report column is inactive or could not be resolved. Review input line ' + CONVERT(NVARCHAR(12), @Line) + N'. No automatic reactivation.';
                ;THROW 52011, @Message, 1;
            END;
        END;
        IF @SS IS NOT NULL
        BEGIN
            SET @Stage = N'Source schema';
            SET @Active = NULL;
            SELECT @SBD = Source_DB_Code, @Active = Is_Active FROM dbo.Source_database_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Schema_Name = @SS;
            IF @SBD IS NULL
            BEGIN
                INSERT dbo.Source_database_tbl (Schema_Name) VALUES (@SS);
                SELECT @SBD = Source_DB_Code, @Active = Is_Active FROM dbo.Source_database_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Schema_Name = @SS;
                SET @DA = 'CREATED';
            END
            ELSE SET @DA = 'REUSED';
            IF @SBD IS NULL OR ISNULL(@Active, 0) <> 1
            BEGIN
                SET @Message = N'Source schema is inactive or could not be resolved. Review input line ' + CONVERT(NVARCHAR(12), @Line) + N'. No automatic reactivation.';
                ;THROW 52011, @Message, 1;
            END;
        END;
        IF @SS IS NOT NULL
        BEGIN
            SET @Stage = N'Source table';
            SET @Active = NULL;
            SELECT @STC = Source_Table_Code, @Active = Is_Active FROM dbo.Source_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Source_DB_Code = @SBD AND Source_Table_Name = @ST;
            IF @STC IS NULL
            BEGIN
                INSERT dbo.Source_tbl (Source_DB_Code, Source_Table_Name) VALUES (@SBD, @ST);
                SELECT @STC = Source_Table_Code, @Active = Is_Active FROM dbo.Source_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Source_DB_Code = @SBD AND Source_Table_Name = @ST;
                SET @TA = 'CREATED';
            END
            ELSE SET @TA = 'REUSED';
            IF @STC IS NULL OR ISNULL(@Active, 0) <> 1
            BEGIN
                SET @Message = N'Source table is inactive or could not be resolved. Review input line ' + CONVERT(NVARCHAR(12), @Line) + N'. No automatic reactivation.';
                ;THROW 52011, @Message, 1;
            END;
        END;
        IF @SS IS NOT NULL
        BEGIN
            SET @Stage = N'Source column';
            SET @Active = NULL;
            SELECT @SCC = Source_Column_Code, @Active = Is_Active FROM dbo.Source_column_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Source_Table_Code = @STC AND Source_Column_Name = @SC;
            IF @SCC IS NULL
            BEGIN
                INSERT dbo.Source_column_tbl (Source_Table_Code, Source_Column_Name) VALUES (@STC, @SC);
                SELECT @SCC = Source_Column_Code, @Active = Is_Active FROM dbo.Source_column_tbl WITH (UPDLOCK, HOLDLOCK) WHERE Source_Table_Code = @STC AND Source_Column_Name = @SC;
                SET @SA = 'CREATED';
            END
            ELSE SET @SA = 'REUSED';
            IF @SCC IS NULL OR ISNULL(@Active, 0) <> 1
            BEGIN
                SET @Message = N'Source column is inactive or could not be resolved. Review input line ' + CONVERT(NVARCHAR(12), @Line) + N'. No automatic reactivation.';
                ;THROW 52011, @Message, 1;
            END;
        END;
        IF @SCC IS NOT NULL
        BEGIN
            SET @Stage = N'Column mapping';
            SET @Active = NULL;
            SELECT @Active = Is_Active FROM dbo.Report_Column_Mapping_tbl WITH (UPDLOCK, HOLDLOCK)
            WHERE Report_Column_Code = @RCC AND Source_Column_Code = @SCC;
            IF @Active IS NULL
            BEGIN
                INSERT dbo.Report_Column_Mapping_tbl (Report_Column_Code, Source_Column_Code) VALUES (@RCC, @SCC);
                SET @MA = 'CREATED';
            END
            ELSE IF @Active = 1 SET @MA = 'REUSED';
            ELSE
            BEGIN
                ;THROW 52012, 'Mapping exists but is inactive. Review and reactivate separately if appropriate.', 1;
            END;
        END;
        INSERT @Results VALUES (@Line, @ReportCode, @RTC, @RCC, @SBD, @STC, @SCC, @RA, @CA, @DA, @TA, @SA, @MA);
        SET @Line += 1;
    END;
    SET @Line = NULL;
    SET @Stage = N'View verification';
    INSERT @ViewRows
    SELECT v.Report_Code, v.Report_Table_Code, v.Report_Column_Code, v.Source_DB_Code, v.Source_Table_Code, v.Source_Column_Code
    FROM dbo.Report_vw v
    WHERE EXISTS (SELECT 1 FROM @Results r WHERE r.Report_Column_Code = v.Report_Column_Code AND r.Source_Column_Code = v.Source_Column_Code);
    IF EXISTS (SELECT 1 FROM @Results r WHERE r.Source_Column_Code IS NOT NULL AND NOT EXISTS
        (SELECT 1 FROM @ViewRows v WHERE v.Report_Code = r.Report_Code AND v.Report_Table_Code = r.Report_Table_Code
        AND v.Report_Column_Code = r.Report_Column_Code AND v.Source_DB_Code = r.Source_DB_Code
        AND v.Source_Table_Code = r.Source_Table_Code AND v.Source_Column_Code = r.Source_Column_Code))
    BEGIN
        ;THROW 52013, 'Requested active mapping is missing from Report_vw or has inconsistent parent codes.', 1;
    END;

    IF @CommitChanges = 1 COMMIT TRANSACTION;
    ELSE ROLLBACK TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
    SELECT @Execution_ID AS Execution_ID, 'FAILED' AS RegistrationStatus, @Line AS FailedInputLine,
           @Stage AS FailedStage, ERROR_NUMBER() AS ErrorNumber, ERROR_MESSAGE() AS ErrorMessage;
    THROW;
END CATCH;

-- Table variables retain the captured results after rollback. In preview these codes are provisional.
SELECT @Execution_ID AS Execution_ID, CASE WHEN @CommitChanges = 1 THEN 'COMMITTED' ELSE 'PREVIEW_PASS' END AS RegistrationStatus,
       CASE WHEN @CommitChanges = 1 THEN 'COMMITTED' ELSE 'ROLLED_BACK' END AS TransactionStatus,
       @ReportCode AS Report_Code, @ReportName AS ReportName, @PhysicalTable AS PhysicalTable,
       (SELECT COUNT(*) FROM @Input) AS InputRows,
       (SELECT COUNT(*) FROM @ViewRows) AS DistinctRequestedViewRows;
SELECT
    SUM(CASE WHEN ReportTableAction = 'CREATED' THEN 1 ELSE 0 END) AS NewReportTables,
    SUM(CASE WHEN ReportColumnAction = 'CREATED' THEN 1 ELSE 0 END) AS NewReportColumns,
    SUM(CASE WHEN SchemaAction = 'CREATED' THEN 1 ELSE 0 END) AS NewSourceSchemas,
    SUM(CASE WHEN SourceTableAction = 'CREATED' THEN 1 ELSE 0 END) AS NewSourceTables,
    SUM(CASE WHEN SourceColumnAction = 'CREATED' THEN 1 ELSE 0 END) AS NewSourceColumns,
    SUM(CASE WHEN MappingAction = 'CREATED' THEN 1 ELSE 0 END) AS NewMappings,
    SUM(CASE WHEN MappingAction = 'REUSED' THEN 1 ELSE 0 END) AS ReusedMappingInputRows
FROM @Results;
SELECT r.InputRowID, r.Report_Code, i.ReportTable, r.Report_Table_Code, i.ReportColumn, r.Report_Column_Code,
       i.SourceSchema, r.Source_DB_Code, i.SourceTable, r.Source_Table_Code, i.SourceColumn, r.Source_Column_Code,
       r.ReportTableAction, r.ReportColumnAction, r.SchemaAction, r.SourceTableAction, r.SourceColumnAction, r.MappingAction
FROM @Results r JOIN @Input i ON i.InputRowID = r.InputRowID ORDER BY r.InputRowID;
SELECT * FROM @ViewRows ORDER BY Report_Table_Code, Report_Column_Code, Source_Column_Code;
GO
