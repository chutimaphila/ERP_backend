-- phpMyAdmin SQL Dump
-- version 5.2.0
-- https://www.phpmyadmin.net/
--
-- Host: localhost
-- Generation Time: Nov 18, 2026 at 01:36 PM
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
-- Database: `kpattgroup_op`
--

-- --------------------------------------------------------

--
-- Table structure for table `customer_incharge`
--

CREATE TABLE `customer_incharge` (
  `ID` int(11) NOT NULL,
  `CUSTOMER_CODE` varchar(10) NOT NULL,
  `EMPLOYEE_CODE` varchar(100) NOT NULL,
  `USERNAME` varchar(50) NOT NULL,
  `INPUT_BY` varchar(50) NOT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_incharge_bk`
--

CREATE TABLE `customer_incharge_bk` (
  `ID` int(11) NOT NULL,
  `CUSTOMER_CODE` varchar(10) NOT NULL,
  `EMPLOYEE_CODE` varchar(10) NOT NULL,
  `USERNAME` varchar(50) NOT NULL,
  `INPUT_BY` varchar(50) NOT NULL,
  `CDATE` datetime NOT NULL,
  `UDATE` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `route_record_data`
--

CREATE TABLE `route_record_data` (
  `ID` int(11) NOT NULL,
  `RDATE` date NOT NULL,
  `RKEY` varchar(30) NOT NULL,
  `CUSTOMER_CODE` varchar(6) NOT NULL,
  `VH_PLATE` varchar(20) NOT NULL,
  `VH_PROVINCE` varchar(50) NOT NULL,
  `TIME_TYPE` varchar(3) NOT NULL,
  `TIME_NUM` varchar(20) NOT NULL,
  `ROUTE_NAME` varchar(50) NOT NULL,
  `DRIVER_CODE` varchar(50) DEFAULT NULL,
  `DRIVER_NAME` varchar(100) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `route_record_data_bk`
--

CREATE TABLE `route_record_data_bk` (
  `ID` int(11) NOT NULL,
  `RDATE` date NOT NULL,
  `RKEY` varchar(30) NOT NULL,
  `CUSTOMER_CODE` varchar(6) NOT NULL,
  `VH_PLATE` varchar(20) NOT NULL,
  `VH_PROVINCE` varchar(50) NOT NULL,
  `TIME_TYPE` varchar(3) NOT NULL,
  `TIME_NUM` varchar(20) NOT NULL,
  `ROUTE_NAME` varchar(50) NOT NULL,
  `DRIVER_CODE` varchar(50) DEFAULT NULL,
  `DRIVER_NAME` varchar(100) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `route_record_mt`
--

CREATE TABLE `route_record_mt` (
  `RDATE` varchar(30) NOT NULL,
  `CUSTOMER_CODE` varchar(6) NOT NULL,
  `REMAKR` varchar(300) DEFAULT NULL,
  `RFILE_NAME` varchar(100) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `route_record_mt_bk`
--

CREATE TABLE `route_record_mt_bk` (
  `RDATE` varchar(30) NOT NULL,
  `CUSTOMER_CODE` varchar(6) NOT NULL,
  `REMAKR` varchar(300) DEFAULT NULL,
  `RFILE_NAME` varchar(100) DEFAULT NULL,
  `UDATE` datetime NOT NULL,
  `CDATE` datetime NOT NULL,
  `INPUT` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `customer_incharge`
--
ALTER TABLE `customer_incharge`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `CUSTOMER_CODE` (`CUSTOMER_CODE`,`EMPLOYEE_CODE`,`USERNAME`) USING BTREE;

--
-- Indexes for table `customer_incharge_bk`
--
ALTER TABLE `customer_incharge_bk`
  ADD PRIMARY KEY (`ID`);

--
-- Indexes for table `route_record_data`
--
ALTER TABLE `route_record_data`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `RDATE` (`RDATE`,`RKEY`,`CUSTOMER_CODE`);

--
-- Indexes for table `route_record_data_bk`
--
ALTER TABLE `route_record_data_bk`
  ADD PRIMARY KEY (`ID`,`UDATE`) USING BTREE;

--
-- Indexes for table `route_record_mt`
--
ALTER TABLE `route_record_mt`
  ADD PRIMARY KEY (`RDATE`,`CUSTOMER_CODE`) USING BTREE;

--
-- Indexes for table `route_record_mt_bk`
--
ALTER TABLE `route_record_mt_bk`
  ADD PRIMARY KEY (`RDATE`,`CUSTOMER_CODE`,`UDATE`) USING BTREE;

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `customer_incharge`
--
ALTER TABLE `customer_incharge`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_incharge_bk`
--
ALTER TABLE `customer_incharge_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `route_record_data`
--
ALTER TABLE `route_record_data`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `route_record_data_bk`
--
ALTER TABLE `route_record_data_bk`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
