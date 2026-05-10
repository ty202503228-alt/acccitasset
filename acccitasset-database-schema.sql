-- ======================================================
-- Database: ezyro_41719019_acccitasset
-- Asset Management System Schema
-- ======================================================

-- Drop database if exists (uncomment if needed)
-- DROP DATABASE IF EXISTS `ezyro_41719019_acccitasset`;

-- Create database
CREATE DATABASE IF NOT EXISTS `ezyro_41719019_acccitasset`
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE `ezyro_41719019_acccitasset`;

-- ======================================================
-- Table: AssetCategories (Hierarchical categories)
-- ======================================================
DROP TABLE IF EXISTS `AssetCategories`;
CREATE TABLE `AssetCategories` (
  `CategoryID` int(11) NOT NULL AUTO_INCREMENT,
  `CategoryName` varchar(100) NOT NULL,
  `CategoryDescription` text DEFAULT NULL,
  `ParentCategoryID` int(11) DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`CategoryID`),
  UNIQUE KEY `CategoryName` (`CategoryName`),
  KEY `idx_categoryname` (`CategoryName`),
  KEY `idx_parentcategory` (`ParentCategoryID`),
  FULLTEXT KEY `ft_category_search` (`CategoryName`,`CategoryDescription`),
  CONSTRAINT `fk_category_parent` FOREIGN KEY (`ParentCategoryID`) REFERENCES `AssetCategories` (`CategoryID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetSuppliers
-- ======================================================
DROP TABLE IF EXISTS `AssetSuppliers`;
CREATE TABLE `AssetSuppliers` (
  `SupplierID` int(11) NOT NULL AUTO_INCREMENT,
  `SupplierName` varchar(100) NOT NULL,
  `ContactPerson` varchar(100) DEFAULT NULL,
  `Email` varchar(100) DEFAULT NULL,
  `Phone` varchar(20) DEFAULT NULL,
  `Mobile` varchar(20) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `TaxID` varchar(50) DEFAULT NULL,
  `Website` varchar(200) DEFAULT NULL,
  `PaymentTerms` varchar(255) DEFAULT NULL,
  `IsActive` tinyint(1) DEFAULT 1,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`SupplierID`),
  KEY `idx_suppliername` (`SupplierName`),
  KEY `idx_email` (`Email`),
  KEY `idx_isactive` (`IsActive`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetLocations
-- ======================================================
DROP TABLE IF EXISTS `AssetLocations`;
CREATE TABLE `AssetLocations` (
  `LocationID` int(11) NOT NULL AUTO_INCREMENT,
  `LocationName` varchar(100) NOT NULL,
  `LocationType` enum('Head Office','Satellite Office','Branch','Warehouse','Other') DEFAULT 'Branch',
  `Building` varchar(100) DEFAULT NULL,
  `Floor` varchar(50) DEFAULT NULL,
  `Room` varchar(50) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `ManagerName` varchar(100) DEFAULT NULL,
  `ManagerEmail` varchar(100) DEFAULT NULL,
  `PhoneNumber` varchar(20) DEFAULT NULL,
  `IsActive` tinyint(1) DEFAULT 1,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`LocationID`),
  KEY `idx_locationname` (`LocationName`),
  KEY `idx_building` (`Building`),
  KEY `idx_isactive` (`IsActive`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: Users
-- ======================================================
DROP TABLE IF EXISTS `Users`;
CREATE TABLE `Users` (
  `UserID` int(11) NOT NULL AUTO_INCREMENT,
  `FullName` varchar(100) DEFAULT NULL,
  `Username` varchar(50) NOT NULL,
  `EmailAddress` varchar(100) NOT NULL,
  `Position` varchar(100) DEFAULT NULL,
  `LocationID` int(11) DEFAULT NULL,
  `PasswordHash` varchar(255) NOT NULL,
  `Role` enum('Admin','Employee') NOT NULL,
  `CanEvaluate` tinyint(1) DEFAULT 0,
  `CanNote` tinyint(1) DEFAULT 0,
  `CanBudgetNote` tinyint(1) DEFAULT 0,
  `CanApprove` tinyint(1) DEFAULT 0,
  `CanEvaluateIncident` tinyint(1) DEFAULT 0,
  `CanNoteIncident` tinyint(1) DEFAULT 0,
  `CanBudgetNoteIncident` tinyint(1) DEFAULT 0,
  `CanApproveIncident` tinyint(1) DEFAULT 0,
  `IsActive` tinyint(1) DEFAULT 1,
  `LastLogin` timestamp NULL DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`UserID`),
  UNIQUE KEY `Username` (`Username`),
  UNIQUE KEY `EmailAddress` (`EmailAddress`),
  KEY `idx_email` (`EmailAddress`),
  KEY `idx_username` (`Username`),
  KEY `idx_role` (`Role`),
  KEY `idx_isactive` (`IsActive`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: Assets (Core asset inventory)
-- ======================================================
DROP TABLE IF EXISTS `Assets`;
CREATE TABLE `Assets` (
  `AssetID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetTag` varchar(50) NOT NULL COMMENT 'Unique identifier/barcode',
  `SerialNumber` varchar(100) DEFAULT NULL,
  `AssetName` varchar(200) NOT NULL,
  `AssetDescription` text DEFAULT NULL,
  `CategoryID` int(11) DEFAULT NULL,
  `LocationID` int(11) DEFAULT NULL,
  `SupplierID` int(11) DEFAULT NULL,
  `Model` varchar(100) DEFAULT NULL,
  `Brand` varchar(100) DEFAULT NULL,
  `Color` varchar(50) DEFAULT NULL,
  `Weight` decimal(10,2) DEFAULT NULL,
  `Dimensions` varchar(100) DEFAULT NULL,
  `PurchaseDate` date DEFAULT NULL,
  `PurchasePrice` decimal(15,2) DEFAULT NULL,
  `CurrentValue` decimal(15,2) DEFAULT NULL,
  `WarrantyExpiry` date DEFAULT NULL,
  `DepreciationRate` decimal(5,2) DEFAULT NULL COMMENT 'Annual depreciation rate in percentage',
  `Status` enum('Available','Assigned','Under Maintenance','Retired','Lost','Damaged') DEFAULT 'Available',
  `Condition` enum('New','Excellent','Good','Fair','Poor','For Repair') DEFAULT 'Good',
  `AssignedTo` int(11) DEFAULT NULL COMMENT 'UserID who currently has this asset',
  `AssignedDate` date DEFAULT NULL,
  `LastAuditedDate` datetime DEFAULT NULL,
  `Notes` text DEFAULT NULL,
  `AssetPhoto` varchar(255) DEFAULT NULL,
  `ImagePath` varchar(500) DEFAULT NULL,
  `DocumentsPath` varchar(500) DEFAULT NULL,
  `QRCode` text DEFAULT NULL,
  `Barcode` text DEFAULT NULL,
  `CreatedBy` int(11) DEFAULT NULL,
  `UpdatedBy` int(11) DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `IsActive` tinyint(1) DEFAULT 1,
  PRIMARY KEY (`AssetID`),
  UNIQUE KEY `AssetTag` (`AssetTag`),
  KEY `idx_assettag` (`AssetTag`),
  KEY `idx_serialnumber` (`SerialNumber`),
  KEY `idx_status` (`Status`),
  KEY `idx_condition` (`Condition`),
  KEY `idx_category` (`CategoryID`),
  KEY `idx_location` (`LocationID`),
  KEY `idx_assignedto` (`AssignedTo`),
  KEY `idx_purchasedate` (`PurchaseDate`),
  KEY `idx_warranty` (`WarrantyExpiry`),
  KEY `idx_isactive` (`IsActive`),
  KEY `fk_assets_supplier` (`SupplierID`),
  KEY `fk_assets_createdby` (`CreatedBy`),
  KEY `fk_assets_updatedby` (`UpdatedBy`),
  KEY `idx_assets_status_location` (`Status`,`LocationID`),
  KEY `idx_assets_category_status` (`CategoryID`,`Status`),
  KEY `idx_createdat` (`CreatedAt`),
  FULLTEXT KEY `ft_asset_search` (`AssetName`,`AssetDescription`,`Notes`),
  CONSTRAINT `fk_assets_assignedto` FOREIGN KEY (`AssignedTo`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_assets_category` FOREIGN KEY (`CategoryID`) REFERENCES `AssetCategories` (`CategoryID`) ON DELETE SET NULL,
  CONSTRAINT `fk_assets_createdby` FOREIGN KEY (`CreatedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_assets_location` FOREIGN KEY (`LocationID`) REFERENCES `AssetLocations` (`LocationID`) ON DELETE SET NULL,
  CONSTRAINT `fk_assets_supplier` FOREIGN KEY (`SupplierID`) REFERENCES `AssetSuppliers` (`SupplierID`) ON DELETE SET NULL,
  CONSTRAINT `fk_assets_updatedby` FOREIGN KEY (`UpdatedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetAssignments
-- ======================================================
DROP TABLE IF EXISTS `AssetAssignments`;
CREATE TABLE `AssetAssignments` (
  `AssignmentID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) NOT NULL,
  `AssignedTo` int(11) NOT NULL,
  `AssignedBy` int(11) NOT NULL,
  `RequestID` int(11) DEFAULT NULL,
  `AssignedDate` datetime NOT NULL,
  `ExpectedReturnDate` date DEFAULT NULL,
  `ActualReturnDate` datetime DEFAULT NULL,
  `ReturnCondition` enum('New','Excellent','Good','Fair','Poor','Damaged') DEFAULT NULL,
  `Purpose` text DEFAULT NULL,
  `Notes` text DEFAULT NULL,
  `AcknowledgmentStatus` enum('Pending','Acknowledged','Rejected') DEFAULT 'Pending',
  `AcknowledgmentDate` datetime DEFAULT NULL,
  `RejectionReason` text DEFAULT NULL,
  `Status` enum('Active','Returned','Overdue') DEFAULT 'Active',
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`AssignmentID`),
  KEY `idx_asset` (`AssetID`),
  KEY `idx_assignedto` (`AssignedTo`),
  KEY `idx_status` (`Status`),
  KEY `idx_assigneddate` (`AssignedDate`),
  KEY `idx_expectedreturn` (`ExpectedReturnDate`),
  KEY `fk_assignments_assignedby` (`AssignedBy`),
  KEY `idx_assignments_dates` (`AssignedDate`,`ExpectedReturnDate`),
  CONSTRAINT `fk_assignments_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignments_assignedby` FOREIGN KEY (`AssignedBy`) REFERENCES `Users` (`UserID`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignments_assignedto` FOREIGN KEY (`AssignedTo`) REFERENCES `Users` (`UserID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetRequests
-- ======================================================
DROP TABLE IF EXISTS `AssetRequests`;
CREATE TABLE `AssetRequests` (
  `RequestID` int(11) NOT NULL AUTO_INCREMENT,
  `RequestedBy` int(11) NOT NULL,
  `AssetID` int(11) DEFAULT NULL COMMENT 'If requesting specific asset',
  `CategoryID` int(11) DEFAULT NULL COMMENT 'If requesting any asset from category',
  `RequestType` enum('New Asset','Replacement','Hardware Replacement','Software / License','Repair','Repair / Check-up','Maintenance','Routine Maintenance','Transfer','Transfer / Borrow') NOT NULL,
  `Priority` enum('Low','Medium','High','Urgent') DEFAULT 'Medium',
  `EstimatedCost` decimal(10,2) DEFAULT NULL,
  `RequestDate` datetime DEFAULT current_timestamp(),
  `RequiredDate` date DEFAULT NULL,
  `Justification` text DEFAULT NULL,
  `Specifications` text DEFAULT NULL,
  `RequestPhoto` varchar(255) DEFAULT NULL,
  `Budget` decimal(15,2) DEFAULT NULL,
  `Status` enum('Pending','Evaluated','Noted','Budget Noted','Approved','Rejected','Fulfilled','Cancelled') DEFAULT 'Pending',
  `EvaluatedBy` int(11) DEFAULT NULL,
  `EvaluatedDate` datetime DEFAULT NULL,
  `NotedBy` int(11) DEFAULT NULL,
  `NotedDate` datetime DEFAULT NULL,
  `BudgetNotedBy` int(11) DEFAULT NULL,
  `BudgetNotedDate` datetime DEFAULT NULL,
  `ApprovedBy` int(11) DEFAULT NULL,
  `ApprovalDate` datetime DEFAULT NULL,
  `ApprovalComments` text DEFAULT NULL,
  `FulfilledBy` int(11) DEFAULT NULL,
  `FulfilledDate` datetime DEFAULT NULL,
  `Notes` text DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `AdminComments` text DEFAULT NULL,
  PRIMARY KEY (`RequestID`),
  KEY `idx_requestedby` (`RequestedBy`),
  KEY `idx_status` (`Status`),
  KEY `idx_requestdate` (`RequestDate`),
  KEY `idx_priority` (`Priority`),
  KEY `idx_requesttype` (`RequestType`),
  KEY `fk_requests_asset` (`AssetID`),
  KEY `fk_requests_category` (`CategoryID`),
  KEY `fk_requests_approvedby` (`ApprovedBy`),
  KEY `fk_requests_fulfilledby` (`FulfilledBy`),
  KEY `idx_requests_status_priority` (`Status`,`Priority`),
  KEY `fk_req_eval` (`EvaluatedBy`),
  KEY `fk_req_noted` (`NotedBy`),
  KEY `fk_req_budget` (`BudgetNotedBy`),
  CONSTRAINT `fk_req_budget` FOREIGN KEY (`BudgetNotedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_req_eval` FOREIGN KEY (`EvaluatedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_req_noted` FOREIGN KEY (`NotedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_requests_approvedby` FOREIGN KEY (`ApprovedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_requests_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE SET NULL,
  CONSTRAINT `fk_requests_category` FOREIGN KEY (`CategoryID`) REFERENCES `AssetCategories` (`CategoryID`) ON DELETE SET NULL,
  CONSTRAINT `fk_requests_fulfilledby` FOREIGN KEY (`FulfilledBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_requests_requestedby` FOREIGN KEY (`RequestedBy`) REFERENCES `Users` (`UserID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetMaintenance
-- ======================================================
DROP TABLE IF EXISTS `AssetMaintenance`;
CREATE TABLE `AssetMaintenance` (
  `MaintenanceID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) NOT NULL,
  `RequestID` int(11) DEFAULT NULL,
  `MaintenanceType` enum('Preventive','Corrective','Emergency','Routine') NOT NULL,
  `MaintenanceDate` date NOT NULL,
  `PerformedBy` varchar(100) DEFAULT NULL,
  `Cost` decimal(15,2) DEFAULT NULL,
  `Description` text DEFAULT NULL,
  `Notes` text DEFAULT NULL,
  `NextMaintenanceDate` date DEFAULT NULL,
  `Attachments` varchar(500) DEFAULT NULL,
  `Status` enum('Scheduled','In Progress','Completed','Cancelled','Retired') DEFAULT 'Scheduled',
  `CreatedBy` int(11) DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`MaintenanceID`),
  KEY `idx_asset` (`AssetID`),
  KEY `idx_maintenancedate` (`MaintenanceDate`),
  KEY `idx_type` (`MaintenanceType`),
  KEY `idx_status` (`Status`),
  KEY `idx_nextdate` (`NextMaintenanceDate`),
  KEY `fk_maintenance_createdby` (`CreatedBy`),
  KEY `idx_maintenance_dates` (`MaintenanceDate`,`NextMaintenanceDate`),
  CONSTRAINT `fk_maintenance_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE CASCADE,
  CONSTRAINT `fk_maintenance_createdby` FOREIGN KEY (`CreatedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetIncidents
-- ======================================================
DROP TABLE IF EXISTS `AssetIncidents`;
CREATE TABLE `AssetIncidents` (
  `IncidentID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) NOT NULL,
  `ReportedBy` int(11) NOT NULL,
  `IncidentType` enum('Lost','Damaged','Malfunctioning') NOT NULL,
  `IncidentDate` date DEFAULT NULL,
  `IncidentTime` time DEFAULT NULL,
  `Severity` enum('Minor','Major','Critical') DEFAULT NULL,
  `Description` text NOT NULL,
  `IncidentPhoto` varchar(255) DEFAULT NULL,
  `Status` enum('Pending','Evaluated','Noted','Budget Noted','Approved','In Progress','Resolved','Rejected','Cancelled') DEFAULT 'Pending',
  `AdminComments` text DEFAULT NULL,
  `ReportDate` timestamp NULL DEFAULT current_timestamp(),
  `EvaluatedBy` int(11) DEFAULT NULL,
  `EvaluatedDate` datetime DEFAULT NULL,
  `NotedBy` int(11) DEFAULT NULL,
  `NotedDate` datetime DEFAULT NULL,
  `BudgetNotedBy` int(11) DEFAULT NULL,
  `BudgetNotedDate` datetime DEFAULT NULL,
  `ApprovedBy` int(11) DEFAULT NULL,
  `ApprovalDate` datetime DEFAULT NULL,
  PRIMARY KEY (`IncidentID`),
  KEY `fk_incident_asset` (`AssetID`),
  KEY `fk_incident_user` (`ReportedBy`),
  KEY `idx_reportdate` (`ReportDate`),
  KEY `fk_incident_eval` (`EvaluatedBy`),
  KEY `fk_incident_note` (`NotedBy`),
  KEY `fk_incident_budget` (`BudgetNotedBy`),
  KEY `fk_incident_appr` (`ApprovedBy`),
  CONSTRAINT `fk_incident_appr` FOREIGN KEY (`ApprovedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_incident_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE CASCADE,
  CONSTRAINT `fk_incident_budget` FOREIGN KEY (`BudgetNotedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_incident_eval` FOREIGN KEY (`EvaluatedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_incident_note` FOREIGN KEY (`NotedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL,
  CONSTRAINT `fk_incident_user` FOREIGN KEY (`ReportedBy`) REFERENCES `Users` (`UserID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetAuditLog
-- ======================================================
DROP TABLE IF EXISTS `AssetAuditLog`;
CREATE TABLE `AssetAuditLog` (
  `LogID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) DEFAULT NULL,
  `Action` enum('CREATE','UPDATE','DELETE','ASSIGN','RETURN','MAINTENANCE','TRANSFER','VIEW') NOT NULL,
  `ChangedBy` int(11) NOT NULL,
  `FieldName` varchar(100) DEFAULT NULL,
  `OldValue` text DEFAULT NULL,
  `NewValue` text DEFAULT NULL,
  `IPAddress` varchar(45) DEFAULT NULL,
  `UserAgent` text DEFAULT NULL,
  `ActionDate` timestamp NULL DEFAULT current_timestamp(),
  `Notes` text DEFAULT NULL,
  PRIMARY KEY (`LogID`),
  KEY `idx_asset` (`AssetID`),
  KEY `idx_action` (`Action`),
  KEY `idx_changedby` (`ChangedBy`),
  KEY `idx_actiondate` (`ActionDate`),
  KEY `idx_auditlog_date_action` (`ActionDate`,`Action`),
  CONSTRAINT `fk_audit_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE SET NULL,
  CONSTRAINT `fk_audit_changedby` FOREIGN KEY (`ChangedBy`) REFERENCES `Users` (`UserID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetDocuments
-- ======================================================
DROP TABLE IF EXISTS `AssetDocuments`;
CREATE TABLE `AssetDocuments` (
  `DocumentID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) NOT NULL,
  `DocumentName` varchar(200) NOT NULL,
  `DocumentType` enum('Invoice','Warranty','Manual','Certificate','Other') NOT NULL,
  `FilePath` varchar(500) NOT NULL,
  `FileSize` int(11) DEFAULT NULL COMMENT 'Size in bytes',
  `FileType` varchar(50) DEFAULT NULL,
  `UploadedBy` int(11) DEFAULT NULL,
  `UploadDate` timestamp NULL DEFAULT current_timestamp(),
  `Description` text DEFAULT NULL,
  `ExpiryDate` date DEFAULT NULL,
  `IsActive` tinyint(1) DEFAULT 1,
  PRIMARY KEY (`DocumentID`),
  KEY `idx_asset` (`AssetID`),
  KEY `idx_documenttype` (`DocumentType`),
  KEY `idx_uploaddate` (`UploadDate`),
  KEY `fk_documents_uploadedby` (`UploadedBy`),
  CONSTRAINT `fk_documents_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE CASCADE,
  CONSTRAINT `fk_documents_uploadedby` FOREIGN KEY (`UploadedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetInsurance
-- ======================================================
DROP TABLE IF EXISTS `AssetInsurance`;
CREATE TABLE `AssetInsurance` (
  `InsuranceID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) NOT NULL,
  `PolicyNumber` varchar(100) NOT NULL,
  `InsuranceProvider` varchar(200) DEFAULT NULL,
  `CoverageAmount` decimal(15,2) DEFAULT NULL,
  `PremiumAmount` decimal(15,2) DEFAULT NULL,
  `StartDate` date NOT NULL,
  `EndDate` date NOT NULL,
  `ContactNumber` varchar(20) DEFAULT NULL,
  `ContactEmail` varchar(100) DEFAULT NULL,
  `Documents` varchar(500) DEFAULT NULL,
  `Status` enum('Active','Expired','Cancelled','Pending') DEFAULT 'Active',
  `Notes` text DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`InsuranceID`),
  KEY `idx_asset` (`AssetID`),
  KEY `idx_policy` (`PolicyNumber`),
  KEY `idx_status` (`Status`),
  KEY `idx_enddate` (`EndDate`),
  CONSTRAINT `fk_insurance_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Table: AssetDepreciationLog
-- ======================================================
DROP TABLE IF EXISTS `AssetDepreciationLog`;
CREATE TABLE `AssetDepreciationLog` (
  `DepreciationID` int(11) NOT NULL AUTO_INCREMENT,
  `AssetID` int(11) NOT NULL,
  `Period` date NOT NULL COMMENT 'Month/Year of depreciation',
  `StartingValue` decimal(15,2) DEFAULT NULL,
  `DepreciationAmount` decimal(15,2) DEFAULT NULL,
  `EndingValue` decimal(15,2) DEFAULT NULL,
  `DepreciationRate` decimal(5,2) DEFAULT NULL,
  `CalculatedBy` int(11) DEFAULT NULL,
  `CreatedAt` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`DepreciationID`),
  UNIQUE KEY `unique_asset_period` (`AssetID`,`Period`),
  KEY `idx_asset` (`AssetID`),
  KEY `idx_period` (`Period`),
  KEY `fk_depreciation_calculatedby` (`CalculatedBy`),
  CONSTRAINT `fk_depreciation_asset` FOREIGN KEY (`AssetID`) REFERENCES `Assets` (`AssetID`) ON DELETE CASCADE,
  CONSTRAINT `fk_depreciation_calculatedby` FOREIGN KEY (`CalculatedBy`) REFERENCES `Users` (`UserID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ======================================================
-- Sample Insert Statements (Optional)
-- ======================================================

-- Insert default admin user (password: admin123)
INSERT INTO `Users` (`FullName`, `Username`, `EmailAddress`, `PasswordHash`, `Role`, `IsActive`) 
VALUES ('System Administrator', 'admin', 'admin@system.com', 'admin123', 'Admin', 1);

-- Insert sample category structure
INSERT INTO `AssetCategories` (`CategoryName`, `CategoryDescription`, `ParentCategoryID`) VALUES
('Hardware', 'Physical hardware assets', NULL),
('Laptop', 'Portable computers', 1),
('Desktop', 'Desktop computers', 1),
('Printer', 'Printing devices', 1),
('Mobile Device', 'Smartphones and tablets', 1),
('Monitor', 'Display screens', 1),
('Software', 'Software licenses', NULL),
('Windows License', 'Microsoft Windows operating system licenses', 7),
('Office License', 'Microsoft Office product licenses', 7);

-- Insert sample location
INSERT INTO `AssetLocations` (`LocationName`, `LocationType`) VALUES
('Main Office', 'Head Office'),
('IT Department', 'Branch'),
('Administration', 'Head Office');

-- ======================================================
-- End of Schema
-- ======================================================