-- DevAtlas offline registration protocol 1.
-- Adapted from supplied Central_DB_Register_Report_Metadata.sql orchestration.
-- Review with DBA; run in a fresh SSMS session, SQLCMD mode OFF.
USE [central_db];
GO
-- Refuse a caller transaction without rolling it back or honoring XACT_ABORT.
IF @@TRANCOUNT<>0
BEGIN
    RAISERROR(N'Use a fresh central_db session without an open transaction.',16,1);
    RETURN;
END;
SET NOCOUNT ON;
SET XACT_ABORT ON;
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
SET ANSI_PADDING ON;
SET ANSI_WARNINGS ON;
SET CONCAT_NULL_YIELDS_NULL ON;
SET ARITHABORT ON;
SET NUMERIC_ROUNDABORT OFF;
{{INPUT}}
DECLARE @Tables table (
    TableNo int PRIMARY KEY,
    TableName nvarchar(128) NOT NULL UNIQUE,
    From_SQL nvarchar(max) NULL, Join_SQL nvarchar(max) NULL,
    Where_SQL nvarchar(max) NULL, Group_By_SQL nvarchar(max) NULL, Having_SQL nvarchar(max) NULL,
    RTC varchar(12) NULL
);
DECLARE @Columns table (
    ColumnNo int PRIMARY KEY, TableNo int NOT NULL,
    ColumnName nvarchar(128) NOT NULL,
    DataType nvarchar(128) NULL, DataLength int NULL,
    NumPrecision int NULL, NumScale int NULL,
    Nullable bit NOT NULL DEFAULT (1), ColumnOrder int NULL,
    Transformation_SQL nvarchar(max) NULL,
    RCC varchar(12) NULL,
    UNIQUE(TableNo,ColumnName)
);
DECLARE @Mappings table (
    MappingNo int IDENTITY(1,1) PRIMARY KEY,
    ColumnNo int NOT NULL,
    ServerName nvarchar(128) NULL, DatabaseName nvarchar(128) NULL,
    SchemaName nvarchar(128) NOT NULL, SourceTable nvarchar(128) NOT NULL,
    SourceColumn nvarchar(128) NOT NULL, MappingRemarks nvarchar(max) NULL,
    SBD varchar(12) NULL, STC varchar(12) NULL, SCC varchar(12) NULL
);
{{ROWS}}
DECLARE @RPT varchar(12), @RTC varchar(12), @RCC varchar(12), @SBD varchar(12),
        @STC varchar(12), @SCC varchar(12), @Physical sysname,
        @No int, @TableNo int, @Name nvarchar(128), @Type nvarchar(128),
        @Length int, @Precision int, @Scale int, @Nullable bit, @Order int,
        @From nvarchar(max), @Join nvarchar(max), @Where nvarchar(max),
        @Group nvarchar(max), @Having nvarchar(max), @Formula nvarchar(max),
        @Server nvarchar(128), @Database nvarchar(128), @Schema nvarchar(128),
        @SourceTable nvarchar(128), @SourceColumn nvarchar(128), @MappingRemarks nvarchar(max),
        @Execution_ID uniqueidentifier, @Stage nvarchar(100)=N'Input validation';
BEGIN TRY
IF @ExpectedServer IS NOT NULL AND ISNULL(CONVERT(nvarchar(128),SERVERPROPERTY('ServerName')),N'')<>@ExpectedServer
    THROW 51822, 'This commit export belongs to a different SQL Server than its approved rollback test.', 1;
IF DB_NAME()<>N'central_db' OR @@TRANCOUNT<>0
    THROW 51800, 'Use a fresh central_db session without an open transaction.', 1;
-- Existing-report workflows must never create a missing master. Check before any registration call.
IF OBJECT_ID(N'dbo.consol_data',N'U') IS NULL
    THROW 51823, 'The consol_data master table is missing.', 1;
IF @ExistingReportCode IS NOT NULL AND NOT EXISTS(SELECT 1 FROM dbo.consol_data WHERE ReportCode=@ExistingReportCode)
BEGIN
    SELECT N'REPORT_NOT_FOUND' AS Status,@ExistingReportCode AS ReportCode,N'Report does not exist in consol_data.' AS Message;
    SELECT (SELECT 1 AS [@protocol],N'execution' AS [@kind],@ExportId AS [@export_id],
        @DraftId AS [@draft_id],@DraftVersion AS [@draft_version],@DocumentHash AS [@document_hash],
        @ExportMode AS [@mode],@CreatePhysicalColumns AS [@synchronize],DB_NAME() AS [@database],
        CONVERT(nvarchar(128),SERVERPROPERTY('ServerName')) AS [@server],CONVERT(nvarchar(40),SYSDATETIMEOFFSET(),127) AS [@recorded_at],
        N'REPORT_NOT_FOUND' AS [@status],N'Report does not exist in consol_data.' AS [@error_message]
        FOR XML PATH('centraldb'),TYPE) AS DevAtlasResult;
    RETURN;
END;
IF USER_NAME()<>N'dbo' AND ISNULL(IS_ROLEMEMBER(N'db_owner'),0)<>1
    THROW 51801, 'This administrative batch requires dbo or db_owner.', 1;
IF OBJECT_ID(N'dbo.usp_RegisterReport',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_RegisterReportTable',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_RegisterReportColumn',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_RegisterSourceDatabase',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_RegisterSourceTable',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_RegisterSourceColumn',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_RegisterColumnMapping',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_ConfigureReportColumnType',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_SyncReportColumns',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_ValidateCode',N'P') IS NULL
   OR OBJECT_ID(N'dbo.usp_CodeLock',N'P') IS NULL
   OR OBJECT_ID(N'dbo.ufn_Phase6B_FKGroup') IS NULL
    THROW 51802, 'Required registration or synchronization API missing.', 1;

    SET @ExistingReportCode=NULLIF(LTRIM(RTRIM(@ExistingReportCode)),N'');
    SET @NewReportName=NULLIF(LTRIM(RTRIM(@NewReportName)),N'');
    IF (@ExistingReportCode IS NULL AND @NewReportName IS NULL)
       OR (@ExistingReportCode IS NOT NULL AND @NewReportName IS NOT NULL)
        THROW 51803, 'Specify exactly one existing report code or new report name.', 1;
    IF @CommitChanges IS NULL OR @CreatePhysicalColumns IS NULL
        THROW 51804, 'Execution flags cannot be NULL.', 1;
    IF NOT EXISTS(SELECT 1 FROM @Tables)
        THROW 51805, 'Fill in the logical report table input first.', 1;
    IF EXISTS(SELECT 1 FROM @Tables WHERE TableNo<=0 OR LEN(LTRIM(RTRIM(TableName)))=0
        OR DATALENGTH(TableName)<>DATALENGTH(LTRIM(RTRIM(TableName))))
        THROW 51806, 'Invalid local table number or table name (remove surrounding spaces).', 1;
    IF EXISTS(SELECT 1 FROM @Columns c LEFT JOIN @Tables t ON t.TableNo=c.TableNo
       WHERE t.TableNo IS NULL OR c.ColumnNo<=0 OR LEN(LTRIM(RTRIM(c.ColumnName)))=0
          OR DATALENGTH(c.ColumnName)<>DATALENGTH(LTRIM(RTRIM(c.ColumnName)))
          OR c.ColumnName IN (N'DataID',N'InsertedAt',N'Report_Table_Code')
          OR c.ColumnOrder<=0 OR (c.DataType IS NULL AND
             (c.DataLength IS NOT NULL OR c.NumPrecision IS NOT NULL OR c.NumScale IS NOT NULL)))
        THROW 51807, 'Invalid target column input, local reference, reserved name or type parameters.', 1;
    IF EXISTS(SELECT 1 FROM @Mappings m LEFT JOIN @Columns c ON c.ColumnNo=m.ColumnNo
       WHERE c.ColumnNo IS NULL OR LEN(LTRIM(RTRIM(m.SchemaName)))=0
          OR LEN(LTRIM(RTRIM(m.SourceTable)))=0 OR LEN(LTRIM(RTRIM(m.SourceColumn)))=0)
        THROW 51808, 'Invalid mapping: specify a target ColumnNo and all source names.', 1;

    BEGIN TRANSACTION;
    EXEC dbo.usp_CodeLock;
    SET @Stage=N'Master report';
    IF @ExistingReportCode IS NULL
        EXEC dbo.usp_RegisterReport @ReportName=@NewReportName,@SMFCode=@SMFCode,
             @Recipient=@Recipient,@Department=@Department,@GroupCode=@GroupCode,
             @Frequency=@Frequency,@Schedule=@Schedule,@Fields=@Fields,@SourceSystem=@SourceSystem,
             @Remarks=@Remarks,@Code=@RPT OUTPUT,@EmitResult=0;
    ELSE
    BEGIN
        EXEC dbo.usp_ValidateCode @ExistingReportCode,'RPT',@RPT OUTPUT;
        IF NOT EXISTS(SELECT 1 FROM dbo.consol_data WHERE ReportCode=@RPT)
            THROW 51809, 'Existing report not found.', 1;
    END;
    SELECT @Physical=TableName FROM dbo.consol_data WHERE ReportCode=@RPT;
    IF @Physical IS NULL OR OBJECT_ID(N'dbo.'+QUOTENAME(@Physical),N'U') IS NULL
        THROW 51810, 'Physical report table missing.', 1;

    SET @Stage=N'Logical report tables';
    WHILE EXISTS(SELECT 1 FROM @Tables WHERE RTC IS NULL)
    BEGIN
        SELECT TOP (1) @No=TableNo,@Name=TableName,@From=From_SQL,@Join=Join_SQL,
            @Where=Where_SQL,@Group=Group_By_SQL,@Having=Having_SQL
        FROM @Tables WHERE RTC IS NULL ORDER BY TableNo;
        EXEC dbo.usp_RegisterReportTable @Report_Code=@RPT,@Table_Name=@Name,
            @From_SQL=@From,@Join_SQL=@Join,@Where_SQL=@Where,@Group_By_SQL=@Group,
            @Having_SQL=@Having,@Code=@RTC OUTPUT,@EmitResult=0;
        IF @RTC IS NULL OR NOT EXISTS(SELECT 1 FROM dbo.Report_tbl WHERE Report_Table_Code=@RTC AND Is_Active=1)
            THROW 51811, 'Logical table missing or inactive.', 1;
        IF EXISTS(SELECT 1 FROM dbo.Report_tbl WHERE Report_Table_Code=@RTC AND
          ((@From IS NOT NULL AND (From_SQL IS NULL OR From_SQL<>@From)) OR
           (@Join IS NOT NULL AND (Join_SQL IS NULL OR Join_SQL<>@Join)) OR
           (@Where IS NOT NULL AND (Where_SQL IS NULL OR Where_SQL<>@Where)) OR
           (@Group IS NOT NULL AND (Group_By_SQL IS NULL OR Group_By_SQL<>@Group)) OR
           (@Having IS NOT NULL AND (Having_SQL IS NULL OR Having_SQL<>@Having))))
            THROW 51812, 'Existing logical table SQL differs; registration will not overwrite it.', 1;
        UPDATE @Tables SET RTC=@RTC WHERE TableNo=@No;
    END;

    SET @Stage=N'Target column registration';
    WHILE EXISTS(SELECT 1 FROM @Columns WHERE RCC IS NULL)
    BEGIN
        SELECT TOP (1) @No=c.ColumnNo,@RTC=t.RTC,@Name=c.ColumnName,@Order=c.ColumnOrder,
            @Formula=c.Transformation_SQL,@Nullable=c.Nullable
        FROM @Columns c JOIN @Tables t ON t.TableNo=c.TableNo WHERE c.RCC IS NULL ORDER BY c.ColumnNo;
        EXEC dbo.usp_RegisterReportColumn @Report_Table_Code=@RTC,@Report_Column_Name=@Name,
            @Column_Order=@Order,@Transformation_SQL=@Formula,@Is_Nullable=@Nullable,
            @Code=@RCC OUTPUT,@EmitResult=0;
        IF @RCC IS NULL OR NOT EXISTS(SELECT 1 FROM dbo.Report_Column_tbl WHERE Report_Column_Code=@RCC AND Is_Active=1)
            THROW 51813, 'Target column missing or inactive.', 1;
        IF EXISTS(SELECT 1 FROM dbo.Report_Column_tbl WHERE Report_Column_Code=@RCC AND
            ((@Order IS NOT NULL AND (Column_Order IS NULL OR Column_Order<>@Order)) OR
             (@Formula IS NOT NULL AND (Transformation_SQL IS NULL OR Transformation_SQL<>@Formula))))
            THROW 51814, 'Existing target metadata differs; registration will not overwrite it.', 1;
        UPDATE @Columns SET RCC=@RCC WHERE ColumnNo=@No;
    END;

    SET @Stage=N'Data type configuration';
    SET @No=0;
    WHILE EXISTS(SELECT 1 FROM @Columns WHERE ColumnNo>@No AND DataType IS NOT NULL)
    BEGIN
        SELECT TOP (1) @No=ColumnNo,@RCC=RCC,@Type=LOWER(LTRIM(RTRIM(DataType))),
            @Length=DataLength,@Precision=NumPrecision,@Scale=NumScale,@Nullable=Nullable
        FROM @Columns WHERE ColumnNo>@No AND DataType IS NOT NULL ORDER BY ColumnNo;
        -- Never silently replace an already configured type, even for the chosen RCC.
        IF EXISTS(SELECT 1 FROM dbo.Report_Column_tbl WHERE Report_Column_Code=@RCC AND Data_Type IS NOT NULL)
           AND EXISTS(SELECT @Type,@Length,@Precision,@Scale,@Nullable EXCEPT
              SELECT Data_Type,Data_Length,CONVERT(int,Numeric_Precision),CONVERT(int,Numeric_Scale),Is_Nullable
              FROM dbo.Report_Column_tbl WHERE Report_Column_Code=@RCC)
            THROW 51815, 'Existing target type differs. Review and use the configuration API explicitly.', 1;
        EXEC dbo.usp_ConfigureReportColumnType @Report_Column_Code=@RCC,@Data_Type=@Type,
            @Data_Length=@Length,@Numeric_Precision=@Precision,@Numeric_Scale=@Scale,
            @Is_Nullable=@Nullable,@ApplyToShared=0,@PreviewOnly=0;
    END;

    SET @Stage=N'Source registration and mappings';
    WHILE EXISTS(SELECT 1 FROM @Mappings WHERE SCC IS NULL)
    BEGIN
        SELECT TOP (1) @No=m.MappingNo,@RCC=c.RCC,@Server=m.ServerName,@Database=m.DatabaseName,
            @Schema=m.SchemaName,@SourceTable=m.SourceTable,@SourceColumn=m.SourceColumn,
            @MappingRemarks=m.MappingRemarks
        FROM @Mappings m JOIN @Columns c ON c.ColumnNo=m.ColumnNo WHERE m.SCC IS NULL ORDER BY m.MappingNo;
        EXEC dbo.usp_RegisterSourceDatabase @Schema_Name=@Schema,@Server_Name=@Server,
            @Database_Name=@Database,@Code=@SBD OUTPUT,@EmitResult=0;
        IF @SBD IS NULL OR NOT EXISTS(SELECT 1 FROM dbo.Source_database_tbl WHERE Source_DB_Code=@SBD AND Is_Active=1)
            THROW 51816, 'Source database/schema missing or inactive.', 1;
        EXEC dbo.usp_RegisterSourceTable @Source_DB_Code=@SBD,@Source_Table_Name=@SourceTable,
            @Code=@STC OUTPUT,@EmitResult=0;
        IF @STC IS NULL OR NOT EXISTS(SELECT 1 FROM dbo.Source_tbl WHERE Source_Table_Code=@STC AND Is_Active=1)
            THROW 51817, 'Source table missing or inactive.', 1;
        EXEC dbo.usp_RegisterSourceColumn @Source_Table_Code=@STC,@Source_Column_Name=@SourceColumn,
            @Code=@SCC OUTPUT,@EmitResult=0;
        IF @SCC IS NULL OR NOT EXISTS(SELECT 1 FROM dbo.Source_column_tbl WHERE Source_Column_Code=@SCC AND Is_Active=1)
            THROW 51818, 'Source column missing or inactive.', 1;
        EXEC dbo.usp_RegisterColumnMapping @Report_Column_Code=@RCC,@Source_Column_Code=@SCC,
            @Mapping_Remarks=@MappingRemarks,@EmitResult=0;
        IF NOT EXISTS(SELECT 1 FROM dbo.Report_Column_Mapping_tbl WHERE Report_Column_Code=@RCC AND Source_Column_Code=@SCC)
            THROW 51819, 'Mapping registration failed verification.', 1;
        IF @MappingRemarks IS NOT NULL AND EXISTS(SELECT 1 FROM dbo.Report_Column_Mapping_tbl
          WHERE Report_Column_Code=@RCC AND Source_Column_Code=@SCC AND (Mapping_Remarks IS NULL OR Mapping_Remarks<>@MappingRemarks))
            THROW 51820, 'Existing mapping remarks differ; registration will not overwrite them.', 1;
        UPDATE @Mappings SET SBD=@SBD,STC=@STC,SCC=@SCC WHERE MappingNo=@No;
    END;

    SET @Stage=N'Optional physical synchronization';
    IF @CreatePhysicalColumns=1
        -- Actual add-only DDL is tested inside this transaction, even in rollback mode.
        EXEC dbo.usp_SyncReportColumns @ReportCode=@RPT,@PreviewOnly=0,@Execution_ID=@Execution_ID OUTPUT;

    SET @Stage=N'Final validation';
    IF XACT_STATE()<>1 OR @@TRANCOUNT<>1
        THROW 51821, 'Unexpected transaction state. Registration cannot commit.', 1;
    DECLARE @Details xml = (SELECT
        (SELECT @RPT AS [@code],@Physical AS [@physical] FOR XML PATH('report'),TYPE),
        (SELECT TableNo AS [@local_no],TableName AS [@name],RTC AS [@code] FROM @Tables ORDER BY TableNo FOR XML PATH('table'),ROOT('tables'),TYPE),
        (SELECT c.ColumnNo AS [@local_no],c.ColumnName AS [@name],t.RTC AS [@table_code],c.RCC AS [@code],
                rc.Data_Type AS [@data_type],rc.Data_Length AS [@data_length],rc.Numeric_Precision AS [@numeric_precision],rc.Numeric_Scale AS [@numeric_scale],rc.Is_Nullable AS [@is_nullable]
         FROM @Columns c JOIN @Tables t ON t.TableNo=c.TableNo JOIN dbo.Report_Column_tbl rc ON rc.Report_Column_Code=c.RCC
         ORDER BY c.ColumnNo FOR XML PATH('column'),ROOT('columns'),TYPE),
        (SELECT m.ColumnNo AS [@column_no],m.SBD AS [@sbd],m.STC AS [@stc],m.SCC AS [@scc],
                m.ServerName AS [@server],m.DatabaseName AS [@database],m.SchemaName AS [@schema],m.SourceTable AS [@table],m.SourceColumn AS [@column]
         FROM @Mappings m ORDER BY m.MappingNo FOR XML PATH('mapping'),ROOT('mappings'),TYPE)
        FOR XML PATH(''),TYPE);
    IF @CommitChanges=1 COMMIT TRANSACTION;
    ELSE ROLLBACK TRANSACTION;
    -- In SSMS open this final XML cell and Save As UTF-8 .xml. Earlier result sets are diagnostics.
    SELECT (SELECT 1 AS [@protocol],N'execution' AS [@kind],@ExportId AS [@export_id],
        @DraftId AS [@draft_id],@DraftVersion AS [@draft_version],@DocumentHash AS [@document_hash],
        @ExportMode AS [@mode],@CreatePhysicalColumns AS [@synchronize],DB_NAME() AS [@database],
        CONVERT(nvarchar(128),SERVERPROPERTY('ServerName')) AS [@server],CONVERT(nvarchar(40),SYSDATETIMEOFFSET(),127) AS [@recorded_at],
        CASE WHEN @CommitChanges=1 THEN N'COMMITTED' ELSE N'PREVIEW_PASS' END AS [@status],
        @Execution_ID AS [@sync_execution_id],@Details AS [*]
        FOR XML PATH('centraldb'),TYPE) AS DevAtlasResult;
END TRY
BEGIN CATCH
    IF XACT_STATE()<>0 ROLLBACK TRANSACTION;
    SELECT (SELECT 1 AS [@protocol],N'execution' AS [@kind],@ExportId AS [@export_id],
        @DraftId AS [@draft_id],@DraftVersion AS [@draft_version],@DocumentHash AS [@document_hash],
        @ExportMode AS [@mode],@CreatePhysicalColumns AS [@synchronize],DB_NAME() AS [@database],
        CONVERT(nvarchar(128),SERVERPROPERTY('ServerName')) AS [@server],CONVERT(nvarchar(40),SYSDATETIMEOFFSET(),127) AS [@recorded_at],
        N'FAILED' AS [@status],@Stage AS [@failed_stage],ERROR_NUMBER() AS [@error_number],ERROR_MESSAGE() AS [@error_message]
        FOR XML PATH('centraldb'),TYPE) AS DevAtlasResult;
    THROW;
END CATCH;
