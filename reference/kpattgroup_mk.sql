-- phpMyAdmin SQL Dump
-- version 5.2.0
-- https://www.phpmyadmin.net/
--
-- Host: localhost
-- Generation Time: Nov 18, 2026 at 01:35 PM
-- Server version: 10.6.22-MariaDB
-- PHP Version: 8.4.27

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `kpattgroup_mk`
--

-- --------------------------------------------------------

--
-- Table structure for table `customer_data`
--

CREATE TABLE `customer_data` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(5) NOT NULL,
  `FULL_NAME` varchar(500) NOT NULL,
  `SHORT_NAME` varchar(50) NOT NULL,
  `CONTRACT_NUMBER` varchar(50) NOT NULL,
  `CONTRACT_TINS` varchar(50) DEFAULT NULL,
  `CONTRACT_NAME` varchar(150) DEFAULT NULL,
  `CONTRACT_PHONENUMBER` varchar(50) DEFAULT NULL,
  `CONTRACT_STARTDATE` date DEFAULT NULL,
  `CONTRACT_ENDDATE` date DEFAULT NULL,
  `ADDRESS` varchar(200) DEFAULT NULL,
  `DISTRICT` varchar(50) DEFAULT NULL,
  `AMPHURE` varchar(30) DEFAULT NULL,
  `PROVINCE` varchar(50) DEFAULT NULL,
  `ZIPCODE` varchar(5) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT_BY` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_data_bk`
--

CREATE TABLE `customer_data_bk` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(5) NOT NULL,
  `FULL_NAME` varchar(500) NOT NULL,
  `SHORT_NAME` varchar(50) NOT NULL,
  `CONTRACT_NUMBER` varchar(50) DEFAULT NULL,
  `CONTRACT_TINS` varchar(50) DEFAULT NULL,
  `CONTRACT_NAME` varchar(150) DEFAULT NULL,
  `CONTRACT_PHONENUMBER` varchar(50) DEFAULT NULL,
  `CONTRACT_STARTDATE` date DEFAULT NULL,
  `CONTRACT_ENDDATE` date DEFAULT NULL,
  `ADDRESS` varchar(200) DEFAULT NULL,
  `DISTRICT` varchar(50) DEFAULT NULL,
  `AMPHURE` varchar(30) DEFAULT NULL,
  `PROVINCE` varchar(50) DEFAULT NULL,
  `ZIPCODE` varchar(5) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT_BY` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_route`
--

CREATE TABLE `customer_route` (
  `CUSTOMER_CODE` varchar(11) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `ID` int(11) NOT NULL,
  `CODE` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `NAME` varchar(500) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `PRICE` varchar(11) DEFAULT NULL,
  `INPUT` varchar(60) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_route_bk`
--

CREATE TABLE `customer_route_bk` (
  `CUSTOMER_CODE` varchar(11) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `ID` int(11) NOT NULL,
  `CODE` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `NAME` varchar(500) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `PRICE` varchar(11) NOT NULL,
  `INPUT` varchar(60) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_time`
--

CREATE TABLE `customer_time` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(6) NOT NULL,
  `TYPE` varchar(3) NOT NULL COMMENT 'IN/OUT',
  `TIME` varchar(20) NOT NULL,
  `INPUT` varchar(60) DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_time_bk`
--

CREATE TABLE `customer_time_bk` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(6) NOT NULL,
  `TYPE` varchar(3) NOT NULL COMMENT 'IN/OUT',
  `TIME` varchar(6) NOT NULL,
  `INPUT` varchar(60) DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_time_mt`
--

CREATE TABLE `customer_time_mt` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(6) NOT NULL,
  `TIME_IN` varchar(20) DEFAULT NULL,
  `TIME_OUT` varchar(20) DEFAULT NULL,
  `INPUT` varchar(60) DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_time_mt_bk`
--

CREATE TABLE `customer_time_mt_bk` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(6) NOT NULL,
  `TIME_IN` varchar(20) NOT NULL,
  `TIME_OUT` varchar(20) NOT NULL,
  `INPUT` varchar(60) DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_vehicles`
--

CREATE TABLE `customer_vehicles` (
  `ID` int(11) NOT NULL,
  `VH_ID` int(11) DEFAULT NULL,
  `CODE` varchar(5) NOT NULL,
  `VH_REGIS_PLATE` varchar(20) NOT NULL,
  `VH_REGIS_PROVINCE` varchar(50) NOT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT_BY` varchar(25) DEFAULT NULL,
  `M_ASSIGN` varchar(2) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_vehicles_bk`
--

CREATE TABLE `customer_vehicles_bk` (
  `ID` int(11) NOT NULL,
  `VH_ID` int(11) DEFAULT NULL,
  `CODE` varchar(5) NOT NULL,
  `VH_REGIS_PLATE` varchar(20) NOT NULL,
  `VH_REGIS_PROVINCE` varchar(50) NOT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT_BY` varchar(25) DEFAULT NULL,
  `M_ASSIGN` varchar(2) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `foo`
--

CREATE TABLE `foo` (
  `id` int(10) UNSIGNED NOT NULL,
  `val` smallint(5) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `quotation`
--

CREATE TABLE `quotation` (
  `quotation_id` int(10) UNSIGNED NOT NULL COMMENT 'PK ภายใน ใช้ผูกตารางลูก',
  `uuid` char(36) NOT NULL COMMENT 'id ที่ UI ใช้อ้างอิง (UUID v4) ระบบสร้างให้ตอน create',
  `quotation_no` varchar(30) NOT NULL COMMENT 'เลขที่ใบเสนอราคา เช่น QT-R-6809-0001',
  `quotation_type` enum('ROUTE','SPECIAL') NOT NULL,
  `quotation_date` date NOT NULL,
  `companycode` varchar(200) NOT NULL,
  `customer_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'อ้าง customer_data.ID',
  `customer_code` varchar(20) DEFAULT NULL COMMENT 'อ้าง customer_data.CODE เช่น CL001',
  `customer_name` varchar(255) NOT NULL,
  `customer_address` varchar(500) DEFAULT NULL,
  `customer_tax_id` varchar(13) DEFAULT NULL,
  `AttnName` varchar(150) DEFAULT NULL COMMENT 'ช่อง "เรียน"',
  `subject` varchar(255) NOT NULL DEFAULT 'ใบเสนอราคารถรับ-ส่งพนักงาน',
  `CreditTerm` smallint(5) UNSIGNED DEFAULT NULL COMMENT 'เครดิตการชำระเงิน ... วัน',
  `PaymentTerm` varchar(20) NOT NULL DEFAULT 'CREDIT',
  `ContractPeriod` varchar(100) DEFAULT NULL COMMENT '[ROUTE] ระยะเวลาสัญญา',
  `contract_start_date` date DEFAULT NULL,
  `contract_end_date` date DEFAULT NULL,
  `SpecialCondition` text DEFAULT NULL COMMENT '[ROUTE] เงื่อนไขพิเศษสำหรับลูกค้า',
  `sales_rep_name` varchar(100) DEFAULT NULL COMMENT 'เช่น Orapan W.',
  `sales_rep_position` varchar(100) DEFAULT NULL COMMENT 'เช่น เจ้าหน้าที่การตลาด',
  `sales_rep_phone` varchar(30) DEFAULT NULL,
  `status` enum('DRAFT','SENT','APPROVED','REJECTED','EXPIRED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  `revision_no` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `parent_quotation_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'ใบต้นทางกรณีออกฉบับแก้ไข',
  `created_by` varchar(50) DEFAULT NULL COMMENT 'username จาก JWT',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='หัวใบเสนอราคา ใช้ร่วมทั้งแบบรายสายรถและรายเที่ยว';

-- --------------------------------------------------------

--
-- Table structure for table `quotation_diesel_ref`
--

CREATE TABLE `quotation_diesel_ref` (
  `RefID` bigint(20) NOT NULL,
  `GroupID` bigint(20) NOT NULL,
  `Price` varchar(100) NOT NULL COMMENT 'ราคาน้ำมันอ้างอิงจุดเดียว',
  `SortOrder` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `quotation_group`
--

CREATE TABLE `quotation_group` (
  `GroupID` bigint(20) NOT NULL,
  `QTNO` varchar(32) NOT NULL,
  `VehicleType` varchar(32) NOT NULL COMMENT 'รหัสจาก VEHICLE_TYPES เช่น BUS40',
  `VehicleName` varchar(100) DEFAULT NULL,
  `FuelPrice` decimal(10,2) DEFAULT NULL,
  `Remark` varchar(255) DEFAULT NULL,
  `SortOrder` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `quotation_item`
--

CREATE TABLE `quotation_item` (
  `ItemID` bigint(20) NOT NULL,
  `GroupID` bigint(20) NOT NULL,
  `SortOrder` int(11) NOT NULL DEFAULT 0,
  `RouteName` varchar(255) DEFAULT NULL,
  `Distance` decimal(10,2) DEFAULT NULL,
  `WorkDate` date DEFAULT NULL,
  `WorkDetail` varchar(500) DEFAULT NULL,
  `PricePerDay` decimal(12,2) DEFAULT NULL,
  `TargetPrice` decimal(12,2) DEFAULT NULL,
  `Remark` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `quotation_item_price`
--

CREATE TABLE `quotation_item_price` (
  `ItemID` bigint(20) NOT NULL,
  `RefID` bigint(20) NOT NULL,
  `Price` decimal(12,2) DEFAULT NULL COMMENT 'ราคาต่อเที่ยวของสายรถนี้ที่ช่วงน้ำมันนี้',
  `TargetPrice` decimal(12,2) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `quotation_status_log`
--

CREATE TABLE `quotation_status_log` (
  `LogID` bigint(20) UNSIGNED NOT NULL,
  `QTNO` varchar(32) NOT NULL,
  `FromStatus` varchar(16) NOT NULL,
  `ToStatus` varchar(16) NOT NULL,
  `ChangedBy` varchar(128) DEFAULT NULL,
  `Reason` varchar(500) DEFAULT NULL,
  `ChangedAt` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `customer_data`
--
ALTER TABLE `customer_data`
  ADD PRIMARY KEY (`ID`,`CODE`,`FULL_NAME`,`SHORT_NAME`,`CONTRACT_NUMBER`) USING BTREE;

--
-- Indexes for table `customer_data_bk`
--
ALTER TABLE `customer_data_bk`
  ADD PRIMARY KEY (`ID`,`CODE`,`UDATE`) USING BTREE;

--
-- Indexes for table `customer_route`
--
ALTER TABLE `customer_route`
  ADD PRIMARY KEY (`ID`,`CUSTOMER_CODE`,`CODE`,`NAME`) USING BTREE,
  ADD UNIQUE KEY `IDX_Route_Code` (`CUSTOMER_CODE`,`CODE`);

--
-- Indexes for table `customer_route_bk`
--
ALTER TABLE `customer_route_bk`
  ADD PRIMARY KEY (`ID`,`UDATE`) USING BTREE,
  ADD UNIQUE KEY `IDX_Route_Code` (`CUSTOMER_CODE`,`CODE`);

--
-- Indexes for table `customer_time`
--
ALTER TABLE `customer_time`
  ADD PRIMARY KEY (`ID`,`TIME`,`TYPE`,`CODE`) USING BTREE;

--
-- Indexes for table `customer_time_bk`
--
ALTER TABLE `customer_time_bk`
  ADD PRIMARY KEY (`ID`,`UDATE`,`TIME`,`TYPE`) USING BTREE;

--
-- Indexes for table `customer_time_mt`
--
ALTER TABLE `customer_time_mt`
  ADD PRIMARY KEY (`ID`,`CODE`) USING BTREE;

--
-- Indexes for table `customer_time_mt_bk`
--
ALTER TABLE `customer_time_mt_bk`
  ADD PRIMARY KEY (`ID`,`CODE`,`TIME_IN`,`TIME_OUT`,`UDATE`) USING BTREE;

--
-- Indexes for table `customer_vehicles`
--
ALTER TABLE `customer_vehicles`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `INX_1` (`CODE`,`VH_REGIS_PLATE`,`VH_REGIS_PROVINCE`) USING BTREE;

--
-- Indexes for table `customer_vehicles_bk`
--
ALTER TABLE `customer_vehicles_bk`
  ADD PRIMARY KEY (`UDATE`),
  ADD KEY `ID` (`ID`) USING BTREE;

--
-- Indexes for table `foo`
--
ALTER TABLE `foo`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `quotation`
--
ALTER TABLE `quotation`
  ADD PRIMARY KEY (`quotation_id`),
  ADD UNIQUE KEY `uq_quotation_uuid` (`uuid`),
  ADD UNIQUE KEY `uq_quotation_no` (`quotation_no`);

--
-- Indexes for table `quotation_diesel_ref`
--
ALTER TABLE `quotation_diesel_ref`
  ADD PRIMARY KEY (`RefID`),
  ADD KEY `ix_ref_group` (`GroupID`,`SortOrder`);

--
-- Indexes for table `quotation_group`
--
ALTER TABLE `quotation_group`
  ADD PRIMARY KEY (`GroupID`),
  ADD UNIQUE KEY `uq_group_qtno_vehicle` (`QTNO`,`VehicleType`);

--
-- Indexes for table `quotation_item`
--
ALTER TABLE `quotation_item`
  ADD PRIMARY KEY (`ItemID`),
  ADD KEY `ix_item_group` (`GroupID`,`SortOrder`);

--
-- Indexes for table `quotation_item_price`
--
ALTER TABLE `quotation_item_price`
  ADD PRIMARY KEY (`ItemID`,`RefID`),
  ADD KEY `ix_price_ref` (`RefID`);

--
-- Indexes for table `quotation_status_log`
--
ALTER TABLE `quotation_status_log`
  ADD PRIMARY KEY (`LogID`),
  ADD KEY `idx_qslog_qtno` (`QTNO`,`ChangedAt`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `customer_data`
--
ALTER TABLE `customer_data`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_data_bk`
--
ALTER TABLE `customer_data_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_route`
--
ALTER TABLE `customer_route`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_route_bk`
--
ALTER TABLE `customer_route_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_time`
--
ALTER TABLE `customer_time`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_time_bk`
--
ALTER TABLE `customer_time_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_time_mt`
--
ALTER TABLE `customer_time_mt`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_time_mt_bk`
--
ALTER TABLE `customer_time_mt_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_vehicles`
--
ALTER TABLE `customer_vehicles`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_vehicles_bk`
--
ALTER TABLE `customer_vehicles_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `foo`
--
ALTER TABLE `foo`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `quotation`
--
ALTER TABLE `quotation`
  MODIFY `quotation_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'PK ภายใน ใช้ผูกตารางลูก';

--
-- AUTO_INCREMENT for table `quotation_diesel_ref`
--
ALTER TABLE `quotation_diesel_ref`
  MODIFY `RefID` bigint(20) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `quotation_group`
--
ALTER TABLE `quotation_group`
  MODIFY `GroupID` bigint(20) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `quotation_item`
--
ALTER TABLE `quotation_item`
  MODIFY `ItemID` bigint(20) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `quotation_status_log`
--
ALTER TABLE `quotation_status_log`
  MODIFY `LogID` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `quotation_diesel_ref`
--
ALTER TABLE `quotation_diesel_ref`
  ADD CONSTRAINT `fk_ref_group` FOREIGN KEY (`GroupID`) REFERENCES `quotation_group` (`GroupID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `quotation_item`
--
ALTER TABLE `quotation_item`
  ADD CONSTRAINT `fk_item_group` FOREIGN KEY (`GroupID`) REFERENCES `quotation_group` (`GroupID`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `quotation_item_price`
--
ALTER TABLE `quotation_item_price`
  ADD CONSTRAINT `fk_price_item` FOREIGN KEY (`ItemID`) REFERENCES `quotation_item` (`ItemID`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_price_ref` FOREIGN KEY (`RefID`) REFERENCES `quotation_diesel_ref` (`RefID`) ON DELETE CASCADE ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
