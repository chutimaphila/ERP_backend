-- phpMyAdmin SQL Dump
-- version 5.2.0
-- https://www.phpmyadmin.net/
--
-- Host: localhost
-- Generation Time: Nov 18, 2026 at 01:34 PM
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
-- Database: `kpattgroup_admin`
--

-- --------------------------------------------------------

--
-- Table structure for table `EM`
--

CREATE TABLE `EM` (
  `ETYPE` varchar(5) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `CODE` varchar(6) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `TNAME` varchar(6) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `FNAME` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `LNAME` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `DEPT` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `POSIT` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `BDATE` date NOT NULL,
  `JDATE` date NOT NULL,
  `RESIGN` date DEFAULT NULL,
  `IDNO` varchar(13) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `TEL` varchar(11) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `ADDRESS` varchar(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `DISTRICTS` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `AMPHURES` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `PROVINCES` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `ZIPCODE` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `BANKNO` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `BANK` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `BANKACC` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `LC_NO` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `LC_TYPE` varchar(50) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `LC_ISSUE` date DEFAULT NULL,
  `LC_EXP` date DEFAULT NULL,
  `HEALTH` varchar(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `HEALTHDATE` date DEFAULT NULL,
  `CRIMINAL` varchar(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `PICTURE` varchar(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL,
  `INPUT_BY` varchar(60) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `employee_mt`
--

CREATE TABLE `employee_mt` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(100) NOT NULL,
  `EMPLOYEE_TYPE` varchar(5) NOT NULL,
  `EMPLOYEE_CODE` varchar(6) NOT NULL,
  `EMPLOYEE_CODE_OLD` varchar(100) DEFAULT NULL,
  `EMAIL` varchar(200) DEFAULT NULL,
  `RFID` varchar(200) DEFAULT NULL,
  `TITLE_NAME` varchar(6) NOT NULL,
  `FNAME` varchar(50) NOT NULL,
  `LNAME` varchar(50) NOT NULL,
  `TNAME` varchar(150) DEFAULT NULL,
  `EnglishTitlename` varchar(5) DEFAULT NULL,
  `EnglishFirstname` varchar(50) DEFAULT NULL,
  `EnglishLastname` varchar(50) DEFAULT NULL,
  `DEPT` varchar(50) NOT NULL,
  `POSIT` varchar(50) NOT NULL,
  `BDATE` date NOT NULL,
  `REGISTOR` date NOT NULL,
  `RESIGN` date DEFAULT NULL,
  `IDENNO` varchar(13) NOT NULL,
  `IDCARD_EXP` date DEFAULT NULL,
  `TEL` varchar(11) NOT NULL,
  `ADDRESS` varchar(100) NOT NULL,
  `DISTRICTS` varchar(20) NOT NULL,
  `AMPHURES` varchar(20) NOT NULL,
  `PROVINCES` varchar(20) NOT NULL,
  `ZIPCODE` varchar(20) NOT NULL,
  `BANK_ACCOUNT` varchar(50) DEFAULT NULL,
  `BANK_NAME` varchar(50) DEFAULT NULL,
  `BANK_OWNER` varchar(50) DEFAULT NULL,
  `DRIVER_LC_NO` varchar(50) DEFAULT NULL,
  `DRIVER_LC_TYPE` varchar(50) DEFAULT NULL,
  `DRIVER_LC_ISSUE` date DEFAULT NULL,
  `DRIVER_LC_ISSUE_LOCA` varchar(500) DEFAULT NULL,
  `DRIVER_LC_EXP` date DEFAULT NULL,
  `HEALTHCHECKUP_NAME` varchar(100) DEFAULT NULL,
  `HEALTHCHECKUP_DATE` date DEFAULT NULL,
  `CRIMINALRECORD_NAME` varchar(100) DEFAULT NULL,
  `PROFILEIMAGE_NAME` varchar(100) DEFAULT NULL,
  `IDCARD_NAME` varchar(100) DEFAULT NULL,
  `DRIVINGLICENSE_NAME` varchar(100) DEFAULT NULL,
  `VACCINE_COVID19` char(1) NOT NULL DEFAULT 'N',
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL,
  `INPUT_BY` varchar(60) DEFAULT NULL,
  `M_CUSTOMER` varchar(5) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `employee_mt_backup`
--

CREATE TABLE `employee_mt_backup` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(100) NOT NULL,
  `EMPLOYEE_TYPE` varchar(5) NOT NULL,
  `EMPLOYEE_CODE` varchar(6) NOT NULL,
  `EMPLOYEE_CODE_OLD` varchar(100) DEFAULT NULL,
  `EMAIL` varchar(200) DEFAULT NULL,
  `RFID` varchar(200) DEFAULT NULL,
  `TITLE_NAME` varchar(6) NOT NULL,
  `FNAME` varchar(50) NOT NULL,
  `LNAME` varchar(50) NOT NULL,
  `TNAME` varchar(150) DEFAULT NULL,
  `EnglishTitlename` varchar(5) DEFAULT NULL,
  `EnglishFirstname` varchar(50) DEFAULT NULL,
  `EnglishLastname` varchar(50) DEFAULT NULL,
  `DEPT` varchar(50) NOT NULL,
  `POSIT` varchar(50) NOT NULL,
  `BDATE` date NOT NULL,
  `REGISTOR` date NOT NULL,
  `RESIGN` date DEFAULT NULL,
  `IDENNO` varchar(13) NOT NULL,
  `IDCARD_EXP` date DEFAULT NULL,
  `TEL` varchar(11) NOT NULL,
  `ADDRESS` varchar(100) NOT NULL,
  `DISTRICTS` varchar(20) NOT NULL,
  `AMPHURES` varchar(20) NOT NULL,
  `PROVINCES` varchar(20) NOT NULL,
  `ZIPCODE` varchar(20) NOT NULL,
  `BANK_ACCOUNT` varchar(50) DEFAULT NULL,
  `BANK_NAME` varchar(50) DEFAULT NULL,
  `BANK_OWNER` varchar(50) DEFAULT NULL,
  `DRIVER_LC_NO` varchar(50) DEFAULT NULL,
  `DRIVER_LC_TYPE` varchar(50) DEFAULT NULL,
  `DRIVER_LC_ISSUE` date DEFAULT NULL,
  `DRIVER_LC_ISSUE_LOCA` varchar(500) DEFAULT NULL,
  `DRIVER_LC_EXP` date DEFAULT NULL,
  `HEALTHCHECKUP_NAME` varchar(100) DEFAULT NULL,
  `HEALTHCHECKUP_DATE` date DEFAULT NULL,
  `CRIMINALRECORD_NAME` varchar(100) DEFAULT NULL,
  `PROFILEIMAGE_NAME` varchar(100) DEFAULT NULL,
  `IDCARD_NAME` varchar(100) DEFAULT NULL,
  `DRIVINGLICENSE_NAME` varchar(100) DEFAULT NULL,
  `VACCINE_COVID19` char(1) NOT NULL DEFAULT 'N',
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL,
  `INPUT_BY` varchar(60) DEFAULT NULL,
  `M_CUSTOMER` varchar(5) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `employee_mt_resign`
--

CREATE TABLE `employee_mt_resign` (
  `ID` int(11) NOT NULL,
  `CODE` varchar(100) NOT NULL,
  `EMPLOYEE_TYPE` varchar(5) NOT NULL,
  `EMPLOYEE_CODE` varchar(6) NOT NULL,
  `EMPLOYEE_CODE_OLD` varchar(100) DEFAULT NULL,
  `EMAIL` varchar(200) DEFAULT NULL,
  `RFID` varchar(200) DEFAULT NULL,
  `TITLE_NAME` varchar(6) NOT NULL,
  `FNAME` varchar(50) NOT NULL,
  `LNAME` varchar(50) NOT NULL,
  `TNAME` varchar(150) DEFAULT NULL,
  `EnglishTitlename` varchar(5) DEFAULT NULL,
  `EnglishFirstname` varchar(50) DEFAULT NULL,
  `EnglishLastname` varchar(50) DEFAULT NULL,
  `DEPT` varchar(50) NOT NULL,
  `POSIT` varchar(50) NOT NULL,
  `BDATE` date NOT NULL,
  `REGISTOR` date NOT NULL,
  `RESIGN` date DEFAULT NULL,
  `IDENNO` varchar(13) NOT NULL,
  `IDCARD_EXP` date DEFAULT NULL,
  `TEL` varchar(11) NOT NULL,
  `ADDRESS` varchar(100) NOT NULL,
  `DISTRICTS` varchar(20) NOT NULL,
  `AMPHURES` varchar(20) NOT NULL,
  `PROVINCES` varchar(20) NOT NULL,
  `ZIPCODE` varchar(20) NOT NULL,
  `BANK_ACCOUNT` varchar(50) DEFAULT NULL,
  `BANK_NAME` varchar(50) DEFAULT NULL,
  `BANK_OWNER` varchar(50) DEFAULT NULL,
  `DRIVER_LC_NO` varchar(50) DEFAULT NULL,
  `DRIVER_LC_TYPE` varchar(50) DEFAULT NULL,
  `DRIVER_LC_ISSUE` date DEFAULT NULL,
  `DRIVER_LC_ISSUE_LOCA` varchar(500) DEFAULT NULL,
  `DRIVER_LC_EXP` date DEFAULT NULL,
  `HEALTHCHECKUP_NAME` varchar(100) DEFAULT NULL,
  `HEALTHCHECKUP_DATE` date DEFAULT NULL,
  `CRIMINALRECORD_NAME` varchar(100) DEFAULT NULL,
  `PROFILEIMAGE_NAME` varchar(100) DEFAULT NULL,
  `IDCARD_NAME` varchar(100) DEFAULT NULL,
  `DRIVINGLICENSE_NAME` varchar(100) DEFAULT NULL,
  `VACCINE_COVID19` char(1) NOT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL,
  `INPUT_BY` varchar(60) DEFAULT NULL,
  `M_CUSTOMER` varchar(5) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fueloil_record`
--

CREATE TABLE `fueloil_record` (
  `ID` int(50) NOT NULL,
  `LCPLATE` varchar(50) NOT NULL,
  `FILL` varchar(50) NOT NULL,
  `ODOMETER` varchar(50) NOT NULL,
  `LITERQTY` varchar(50) NOT NULL,
  `PAYQTY` varchar(50) NOT NULL,
  `BILLNO` varchar(50) DEFAULT NULL,
  `CREDITCARDNO` varchar(20) DEFAULT NULL,
  `LINEPROFILE` varchar(5000) DEFAULT NULL,
  `CDATE` datetime DEFAULT NULL,
  `UDATE` datetime DEFAULT NULL,
  `UPDATE_USERNAME` varchar(50) DEFAULT NULL,
  `SEDIT` varchar(2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fueloil_record_bk`
--

CREATE TABLE `fueloil_record_bk` (
  `ID` int(11) NOT NULL,
  `LCPLATE` varchar(20) NOT NULL,
  `FILL` varchar(50) NOT NULL,
  `ODOMETER` varchar(11) NOT NULL,
  `LITERQTY` varchar(11) NOT NULL,
  `PAYQTY` varchar(11) NOT NULL,
  `BILLNO` varchar(50) DEFAULT NULL,
  `CREDITCARDNO` varchar(20) DEFAULT NULL,
  `LINEPROFILE` varchar(5000) DEFAULT NULL,
  `CDATE` datetime DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `UPDATE_USERNAME` varchar(50) DEFAULT NULL,
  `SEDIT` varchar(2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `linebot_fuel`
--

CREATE TABLE `linebot_fuel` (
  `USERID` varchar(50) NOT NULL,
  `STATUS` varchar(2) DEFAULT NULL,
  `MESSAGE` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `oilcard_data`
--

CREATE TABLE `oilcard_data` (
  `CARD_ID` varchar(6) NOT NULL,
  `FUEL_STATION` varchar(6) DEFAULT NULL,
  `CARD_NUMBER` varchar(16) NOT NULL,
  `CARD_ISSUE_DATE` date DEFAULT NULL,
  `CARD_EXP_DATE` date DEFAULT NULL,
  `CARD_PWD` varchar(12) NOT NULL,
  `CARD_CASH_BALANCE` int(11) DEFAULT NULL,
  `CARD_REMARK` varchar(150) DEFAULT NULL,
  `INPUT_BY` varchar(20) NOT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `oilcard_data_bk`
--

CREATE TABLE `oilcard_data_bk` (
  `CARD_ID` varchar(6) NOT NULL,
  `CARD_NUMBER` varchar(16) NOT NULL,
  `CARD_ISSUE_DATE` date NOT NULL,
  `CARD_EXP_DATE` date NOT NULL,
  `CARD_PWD` varchar(12) NOT NULL,
  `CARD_CASH_BALANCE` int(11) DEFAULT NULL,
  `CARD_REMARK` varchar(150) DEFAULT NULL,
  `INPUT_BY` varchar(20) NOT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `oilcard_monthly_report`
--

CREATE TABLE `oilcard_monthly_report` (
  `Id_Report` int(11) NOT NULL,
  `Card_Id` varchar(16) DEFAULT NULL,
  `MM` int(11) NOT NULL,
  `Cash_Balance` bigint(20) NOT NULL,
  `Cash_Use` int(11) DEFAULT NULL,
  `Cash_Remind` int(11) DEFAULT NULL,
  `Udate` datetime NOT NULL,
  `Cdate` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `test`
--

CREATE TABLE `test` (
  `ID` int(11) NOT NULL,
  `LCPLATE` varchar(20) NOT NULL,
  `FILL` varchar(50) NOT NULL,
  `ODOMETER` varchar(11) NOT NULL,
  `LITERQTY` varchar(11) NOT NULL,
  `PAYQTY` varchar(11) NOT NULL,
  `BILLNO` varchar(50) DEFAULT NULL,
  `CREDITCARDNO` varchar(20) DEFAULT NULL,
  `LINEPROFILE` varchar(500) DEFAULT NULL,
  `CDATE` datetime DEFAULT NULL,
  `UDATE` datetime DEFAULT NULL,
  `UPDATE_USERNAME` varchar(50) DEFAULT NULL,
  `SEDIT` varchar(2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vehicles_data`
--

CREATE TABLE `vehicles_data` (
  `ID` int(11) NOT NULL,
  `VH_CODE` varchar(15) NOT NULL,
  `VH_TYPE` varchar(50) NOT NULL,
  `VH_REGIS_PLATE` varchar(50) NOT NULL,
  `VH_REGIS_PROVINCE` varchar(50) NOT NULL,
  `VH_REGIS_DATE` date DEFAULT NULL,
  `VH_REGIS_FILENAME` varchar(100) NOT NULL,
  `VH_GPS` varchar(50) DEFAULT NULL,
  `VH_CHECKUP_DATE` date DEFAULT NULL,
  `VH_CHECKUP_FILENAME` varchar(100) DEFAULT NULL,
  `VH_MIDYEAR_CHECKUP_DATE` date DEFAULT NULL,
  `INRC_NAME` varchar(50) DEFAULT NULL,
  `INRC_POLICY_NO` varchar(50) DEFAULT NULL,
  `INRC_EXP_DATE` date DEFAULT NULL,
  `INRC_FILENAME` varchar(100) DEFAULT NULL,
  `ACT_NAME` varchar(50) DEFAULT NULL,
  `ACT_POLICY_NO` varchar(50) DEFAULT NULL,
  `ACT_EXP_DATE` date DEFAULT NULL,
  `ACT_FILENAME` varchar(100) DEFAULT NULL,
  `TAX_NUMBER` varchar(50) DEFAULT NULL,
  `TAX_PAY_DATE` date DEFAULT NULL,
  `TAX_EXP_DATE` date DEFAULT NULL,
  `TAX_REF_NO` varchar(50) DEFAULT NULL,
  `TAX_FILENAME` varchar(100) DEFAULT NULL,
  `DRIVER_CODE` varchar(50) DEFAULT NULL,
  `DRIVER_CODE_OLD` varchar(100) DEFAULT NULL,
  `DRIVER_NAME` varchar(100) DEFAULT NULL,
  `OWNER_NAME` varchar(100) DEFAULT NULL,
  `OWNER_ADDRESS` varchar(100) DEFAULT NULL,
  `OWNER_DISTRICTS` varchar(50) DEFAULT NULL,
  `OWNER_AMPHURES` varchar(50) DEFAULT NULL,
  `OWNER_PROVINCES` varchar(50) DEFAULT NULL,
  `OWNER_ZIPCODE` varchar(10) DEFAULT NULL,
  `OWNER_TEL` varchar(50) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT_BY` varchar(60) DEFAULT NULL,
  `M_CUSTOMER` varchar(5) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vehicles_data_bk`
--

CREATE TABLE `vehicles_data_bk` (
  `ID` int(11) DEFAULT NULL,
  `VH_CODE` varchar(15) DEFAULT NULL,
  `VH_TYPE` varchar(50) NOT NULL,
  `VH_REGIS_PLATE` varchar(50) NOT NULL,
  `VH_REGIS_PROVINCE` varchar(50) NOT NULL,
  `VH_REGIS_DATE` date NOT NULL,
  `VH_REGIS_FILENAME` varchar(100) NOT NULL,
  `VH_GPS` varchar(50) DEFAULT NULL,
  `VH_CHECKUP_DATE` date DEFAULT NULL,
  `VH_CHECKUP_FILENAME` varchar(100) DEFAULT NULL,
  `VH_MIDYEAR_CHECKUP_DATE` date DEFAULT NULL,
  `INRC_NAME` varchar(50) DEFAULT NULL,
  `INRC_POLICY_NO` varchar(50) DEFAULT NULL,
  `INRC_EXP_DATE` date DEFAULT NULL,
  `INRC_FILENAME` varchar(100) DEFAULT NULL,
  `ACT_NAME` varchar(50) DEFAULT NULL,
  `ACT_POLICY_NO` varchar(50) DEFAULT NULL,
  `ACT_EXP_DATE` date DEFAULT NULL,
  `ACT_FILENAME` varchar(100) DEFAULT NULL,
  `TAX_NUMBER` varchar(50) DEFAULT NULL,
  `TAX_PAY_DATE` date DEFAULT NULL,
  `TAX_EXP_DATE` date DEFAULT NULL,
  `TAX_REF_NO` varchar(50) DEFAULT NULL,
  `TAX_FILENAME` varchar(100) DEFAULT NULL,
  `DRIVER_CODE` varchar(50) DEFAULT NULL,
  `DRIVER_CODE_OLD` varchar(100) DEFAULT NULL,
  `DRIVER_NAME` varchar(100) DEFAULT NULL,
  `OWNER_NAME` varchar(100) DEFAULT NULL,
  `OWNER_ADDRESS` varchar(100) DEFAULT NULL,
  `OWNER_DISTRICTS` varchar(50) DEFAULT NULL,
  `OWNER_AMPHURES` varchar(50) DEFAULT NULL,
  `OWNER_PROVINCES` varchar(50) DEFAULT NULL,
  `OWNER_ZIPCODE` varchar(10) DEFAULT NULL,
  `OWNER_TEL` varchar(50) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT_BY` varchar(60) DEFAULT NULL,
  `M_CUSTOMER` varchar(5) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vehicles_mt`
--

CREATE TABLE `vehicles_mt` (
  `ID` int(11) NOT NULL,
  `VH_CODE` varchar(6) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `DRIVER_CODE` varchar(6) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `INPUT_BY` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vehicles_type`
--

CREATE TABLE `vehicles_type` (
  `CODE` varchar(3) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `TYPE_NAME` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL,
  `TYPE_NAME_TH` varchar(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `EM`
--
ALTER TABLE `EM`
  ADD PRIMARY KEY (`CODE`);

--
-- Indexes for table `employee_mt`
--
ALTER TABLE `employee_mt`
  ADD PRIMARY KEY (`FNAME`,`LNAME`,`IDENNO`) USING BTREE,
  ADD UNIQUE KEY `ID` (`ID`,`EMPLOYEE_CODE`),
  ADD UNIQUE KEY `FNAME` (`FNAME`,`LNAME`,`RESIGN`) USING BTREE;

--
-- Indexes for table `employee_mt_backup`
--
ALTER TABLE `employee_mt_backup`
  ADD UNIQUE KEY `ID` (`ID`,`EMPLOYEE_CODE`,`UDATE`) USING BTREE;

--
-- Indexes for table `employee_mt_resign`
--
ALTER TABLE `employee_mt_resign`
  ADD UNIQUE KEY `ID` (`ID`,`EMPLOYEE_CODE`,`UDATE`) USING BTREE;

--
-- Indexes for table `fueloil_record`
--
ALTER TABLE `fueloil_record`
  ADD PRIMARY KEY (`ID`);

--
-- Indexes for table `fueloil_record_bk`
--
ALTER TABLE `fueloil_record_bk`
  ADD PRIMARY KEY (`ID`,`UDATE`) USING BTREE;

--
-- Indexes for table `linebot_fuel`
--
ALTER TABLE `linebot_fuel`
  ADD PRIMARY KEY (`USERID`,`CDATE`);

--
-- Indexes for table `oilcard_data`
--
ALTER TABLE `oilcard_data`
  ADD PRIMARY KEY (`CARD_ID`,`CARD_NUMBER`);

--
-- Indexes for table `oilcard_data_bk`
--
ALTER TABLE `oilcard_data_bk`
  ADD PRIMARY KEY (`CARD_ID`,`CARD_NUMBER`,`UDATE`);

--
-- Indexes for table `oilcard_monthly_report`
--
ALTER TABLE `oilcard_monthly_report`
  ADD PRIMARY KEY (`Id_Report`);

--
-- Indexes for table `test`
--
ALTER TABLE `test`
  ADD PRIMARY KEY (`ID`);

--
-- Indexes for table `vehicles_data`
--
ALTER TABLE `vehicles_data`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `VH_CODE` (`VH_CODE`,`VH_REGIS_PLATE`,`VH_REGIS_PROVINCE`),
  ADD UNIQUE KEY `IDX_VH_REGIS` (`VH_REGIS_PLATE`) USING BTREE;

--
-- Indexes for table `vehicles_data_bk`
--
ALTER TABLE `vehicles_data_bk`
  ADD UNIQUE KEY `VH_CODE` (`UDATE`,`ID`,`VH_CODE`,`VH_REGIS_PLATE`,`VH_REGIS_PROVINCE`) USING BTREE;

--
-- Indexes for table `vehicles_mt`
--
ALTER TABLE `vehicles_mt`
  ADD PRIMARY KEY (`ID`);

--
-- Indexes for table `vehicles_type`
--
ALTER TABLE `vehicles_type`
  ADD PRIMARY KEY (`TYPE_NAME`),
  ADD UNIQUE KEY `CODE` (`CODE`,`TYPE_NAME`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `employee_mt`
--
ALTER TABLE `employee_mt`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `employee_mt_resign`
--
ALTER TABLE `employee_mt_resign`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fueloil_record`
--
ALTER TABLE `fueloil_record`
  MODIFY `ID` int(50) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fueloil_record_bk`
--
ALTER TABLE `fueloil_record_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `oilcard_monthly_report`
--
ALTER TABLE `oilcard_monthly_report`
  MODIFY `Id_Report` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `test`
--
ALTER TABLE `test`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `vehicles_data`
--
ALTER TABLE `vehicles_data`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `vehicles_mt`
--
ALTER TABLE `vehicles_mt`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
