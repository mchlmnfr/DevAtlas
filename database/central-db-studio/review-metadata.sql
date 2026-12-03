USE [central_db];
GO
SET NOCOUNT ON;
-- Optional review only; separate result sets are not a consistent import snapshot.
SELECT [ReportCode], [SMFCode], [ReportName], [TableName], [Recipient], [Department], [GroupCode], [Frequency], [Schedule], [Fields], [SourceSystem], [Remarks], [InsertedAt]
FROM dbo.[consol_data]
ORDER BY [ReportCode];

SELECT [Source_DB_Code], [Schema_Name], [Is_Active], [InsertedAt]
FROM dbo.[Source_database_tbl]
ORDER BY [Source_DB_Code];

SELECT [Source_DB_Code], [Source_Table_Code], [Source_Table_Name], [Is_Active], [InsertedAt]
FROM dbo.[Source_tbl]
ORDER BY [Source_Table_Code];

SELECT [Source_Table_Code], [Source_Column_Code], [Source_Column_Name], [Is_Active], [InsertedAt]
FROM dbo.[Source_column_tbl]
ORDER BY [Source_Column_Code];

SELECT [Report_Code], [Report_Table_Code], [Table_Name], [Is_Active], [InsertedAt]
FROM dbo.[Report_tbl]
ORDER BY [Report_Table_Code];

SELECT [Report_Table_Code], [Report_Column_Code], [Report_Column_Name], [Is_Active], [InsertedAt]
FROM dbo.[Report_Column_tbl]
ORDER BY [Report_Column_Code];

SELECT [Report_Column_Code], [Source_Column_Code], [Is_Active], [InsertedAt]
FROM dbo.[Report_Column_Mapping_tbl]
ORDER BY [Report_Column_Code], [Source_Column_Code];

SELECT [Report_Code], [Report_Table_Code], [Report_Column_Code], [Source_DB_Code], [Source_Table_Code], [Source_Column_Code]
FROM dbo.[Report_vw]
ORDER BY [Report_Column_Code], [Source_Column_Code];
GO
