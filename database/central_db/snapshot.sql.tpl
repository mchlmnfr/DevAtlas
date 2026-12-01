-- Read-only SQL Server 2012 metadata export. No registration or code allocation.
-- Fresh SSMS window, SQLCMD mode OFF. Open final DevAtlasResult XML cell; Save As .xml.
USE [central_db];
GO
IF @@TRANCOUNT<>0
BEGIN
    RAISERROR(N'Use a fresh central_db session without an open transaction.',16,1);
    RETURN;
END;
SET NOCOUNT ON;
SET XACT_ABORT ON;
IF DB_NAME()<>N'central_db' OR @@TRANCOUNT<>0
    THROW 51830, 'Use a fresh central_db session.', 1;
-- A serializable read transaction prevents mixed parent/child snapshots. May block writers.
SET TRANSACTION ISOLATION LEVEL SERIALIZABLE;
BEGIN TRY
    BEGIN TRANSACTION;
    DECLARE @Snapshot xml = (SELECT
        1 AS [@protocol],N'snapshot' AS [@kind],{{EXPORT_ID}} AS [@export_id],
        {{DOCUMENT_HASH}} AS [@document_hash],N'snapshot' AS [@mode],N'SNAPSHOT' AS [@status],DB_NAME() AS [@database],
        CONVERT(nvarchar(128),SERVERPROPERTY('ServerName')) AS [@server],CONVERT(nvarchar(40),SYSDATETIMEOFFSET(),127) AS [@recorded_at],
        (SELECT ReportCode AS [@code],ReportName AS [@name],TableName AS [@physical],SMFCode AS [@smf_code],Recipient AS [@recipient],Department AS [@department],GroupCode AS [@group_code],Frequency AS [@frequency],Schedule AS [@schedule],Fields AS [@fields],SourceSystem AS [@source_system],Remarks AS [@remarks]
         FROM dbo.consol_data ORDER BY ReportCode FOR XML PATH('report'),ROOT('reports'),TYPE),
        (SELECT Report_Table_Code AS [@code],Report_Code AS [@report_code],Table_Name AS [@name],From_SQL AS [@from_sql],Join_SQL AS [@join_sql],Where_SQL AS [@where_sql],Group_By_SQL AS [@group_by_sql],Having_SQL AS [@having_sql],Is_Active AS [@active]
         FROM dbo.Report_tbl ORDER BY Report_Table_Code FOR XML PATH('table'),ROOT('tables'),TYPE),
        (SELECT Report_Column_Code AS [@code],Report_Table_Code AS [@table_code],Report_Column_Name AS [@name],Data_Type AS [@data_type],Data_Length AS [@data_length],Numeric_Precision AS [@numeric_precision],Numeric_Scale AS [@numeric_scale],Is_Nullable AS [@is_nullable],Column_Order AS [@column_order],Transformation_SQL AS [@transformation_sql],Default_Value AS [@default_value],Is_Active AS [@active]
         FROM dbo.Report_Column_tbl ORDER BY Report_Column_Code FOR XML PATH('column'),ROOT('columns'),TYPE),
        (SELECT Source_DB_Code AS [@code],Server_Name AS [@server],Database_Name AS [@database],Schema_Name AS [@schema],Is_Active AS [@active]
         FROM dbo.Source_database_tbl ORDER BY Source_DB_Code FOR XML PATH('database'),ROOT('databases'),TYPE),
        (SELECT Source_Table_Code AS [@code],Source_DB_Code AS [@database_code],Source_Table_Name AS [@name],Is_Active AS [@active]
         FROM dbo.Source_tbl ORDER BY Source_Table_Code FOR XML PATH('source'),ROOT('sources'),TYPE),
        (SELECT Source_Column_Code AS [@code],Source_Table_Code AS [@table_code],Source_Column_Name AS [@name],Is_Active AS [@active]
         FROM dbo.Source_column_tbl ORDER BY Source_Column_Code FOR XML PATH('source_column'),ROOT('source_columns'),TYPE),
        (SELECT Report_Column_Code AS [@rcc],Source_Column_Code AS [@scc],Mapping_Remarks AS [@remarks]
         FROM dbo.Report_Column_Mapping_tbl ORDER BY Report_Column_Code,Source_Column_Code FOR XML PATH('mapping'),ROOT('mappings'),TYPE),
        (SELECT r.ReportCode AS [@report_code],c.name AS [@name],ty.name AS [@data_type],c.max_length AS [@max_length_bytes],c.precision AS [@precision],c.scale AS [@scale],c.is_nullable AS [@is_nullable]
         FROM dbo.consol_data r JOIN sys.tables t ON t.name=r.TableName AND t.schema_id=SCHEMA_ID(N'dbo')
         JOIN sys.columns c ON c.object_id=t.object_id JOIN sys.types ty ON ty.user_type_id=c.user_type_id
         ORDER BY r.ReportCode,c.column_id FOR XML PATH('physical_column'),ROOT('physical_columns'),TYPE)
        FOR XML PATH('centraldb'),TYPE);
    COMMIT TRANSACTION;
    SELECT @Snapshot AS DevAtlasResult;
END TRY
BEGIN CATCH
    IF XACT_STATE()<>0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
