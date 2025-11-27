-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 26, 2025 at 06:03 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `cafemanagement`
--

-- --------------------------------------------------------

--
-- Table structure for table `cafe_tables`
--

CREATE TABLE `cafe_tables` (
  `id` int(11) NOT NULL,
  `table_number` varchar(10) NOT NULL,
  `capacity` int(11) NOT NULL,
  `reservation_fee` decimal(10,2) DEFAULT 0.00,
  `table_type` enum('indoor','outdoor') DEFAULT 'indoor',
  `picture` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `cafe_tables`
--

INSERT INTO `cafe_tables` (`id`, `table_number`, `capacity`, `reservation_fee`, `table_type`, `picture`) VALUES
(1, '1', 1, 23.00, 'indoor', 'tables/1_1763559917.png');

-- --------------------------------------------------------

--
-- Table structure for table `category`
--

CREATE TABLE `category` (
  `CategoryID` int(11) NOT NULL,
  `Name` varchar(100) NOT NULL,
  `Image` varchar(255) DEFAULT NULL,
  `Type` enum('Food','Drinks') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `category`
--

INSERT INTO `category` (`CategoryID`, `Name`, `Image`, `Type`) VALUES
(1, 'COFFEE', '8.png', 'Drinks'),
(2, 'LEMONADE & FRUIT JUICES', 'lemonade.png', 'Drinks'),
(3, 'MILK TEA', 'milktea.png', 'Drinks'),
(4, 'PLATTERS', 'Pcat.png', 'Food'),
(5, 'SPECIALTY COFFEE', 'sc.png', 'Drinks'),
(6, 'PREMIUM MATCHA', 'm.png', 'Drinks'),
(7, 'SNACKS', 'scat.png', 'Food'),
(8, 'QUESADILLAS', 'Qcat.png', 'Food'),
(9, 'KOREAN CORNDOGS', 'KDcat.png', 'Food'),
(10, 'CROFFLES', '65.png', 'Food');

-- --------------------------------------------------------

--
-- Table structure for table `customerregistration`
--

CREATE TABLE `customerregistration` (
  `CustomerRegistrationID` int(11) NOT NULL,
  `FullName` varchar(100) NOT NULL,
  `Password` varchar(255) NOT NULL,
  `Address` varchar(255) DEFAULT NULL,
  `ContactNumber` varchar(20) DEFAULT NULL,
  `Email` varchar(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customerregistration`
--

INSERT INTO `customerregistration` (`CustomerRegistrationID`, `FullName`, `Password`, `Address`, `ContactNumber`, `Email`) VALUES
(4, 'RJPA', '$2y$10$rbq.2cb0rTrd7MDO.Fxx6uBTTlLE7Q6FvR4McoOqk5XkcSdjuEZEm', 'SITIO SANTIAGO', '09162874199', 'rj@gamil.com'),
(5, 'Rjp', '$2y$10$n7ROnbnoFVjEn0vwNEGqTuq/iaXV8M.UQGjKXwC6fSzM/PuwStCl6', '2', '2', 'r@gmail.com'),
(6, 'Ryan Joseph Pascua Acbang', '$2y$10$UDhKCVCzAUqFZM8fkwucmOFUu7fmQnMCl74xxeDlmk/tMfmmmbtWy', 'Bolboc, Tuy, Batangas', '09162874192', 'rj@gmail.com'),
(7, 'Ariane Vecinal', '$2y$10$ksbD91kD1rqVyHKcdu3iwumB3ZLMiUYxnQPeNRM.vI3Pq2FmcvAnS', 'Acle, Tuy, Batangas', '098765432', 'ariane@gmail.com'),
(8, 'Ariane Kaye Dalida Vecinal', '$2y$10$poV9ozW81jSOVG92jo5GUemo4ABYvP14b.acwpkeDrwLCgltmmIXa', 'Sitio Putic, San Jose, Tuy, Batangas', '09755632911', 'arianekayevecinal20@gmail.com'),
(9, 'Chedric Bascoguin', '$2y$10$65wtBb9z/TuZpnwf6F0.4.1YkyhKXqK3YJ9obyWxfjm7GTIPBMWy.', 'Bolboc, Tuy, Batangas', '09095417674', 'chedricbascoguin27@gmail.com'),
(10, 'christian anchorez', '$2y$10$8Men2bQKJiJijOLG/p/PO.Ejxp3F5sSSSWAHkKwq6UiU9qFpnij5S', 'Sitio Rizal, Poblacion, Tuy, Batangas', '09384541432', 'anchorezchristian2503@gmail.com'),
(11, 'Noreen Grace Gonzales', '$2y$10$zzwZQ3aduH04txCQ7HU/u.30rj6u1weWZmRHSKcI7zbLErLv9xoO6', 'Lumbangan, Tuy, Batangas', '09277758340', 'gonzalesnoreen@gmail.con'),
(12, 'KURIKONG A. TUMBONG', '$2y$10$/m2RoYuT9vWFXieFTifKJeVoDNzZyymwZ5L9Q0TvpW1bHm/4BIdZ.', 'Bucana Nasugbu Batangas', '09971677617', 'Kurikong123@gmail.com'),
(13, 'Chedric Bascoguin', '$2y$10$.glALR5Y29bDSuy8jWoK6ufimduWcEZcfmzAywt15qeAPF3FQIzQq', 'Luntal, Tuy, Batangas', '09095417674', 'bascoguinchedric20@gmail.con'),
(14, 'Chedric Bascoguin', '$2y$10$mUvPD9/LiN4VR1M7ypeoIOV8ukn/TE9p6cl46sJpaH2aZof8dBIdK', 'Dao, Tuy, Batangas', '09095417674', 'bascoguinchedric20@gmail.com');

-- --------------------------------------------------------

--
-- Table structure for table `ingredients`
--

CREATE TABLE `ingredients` (
  `id` int(11) NOT NULL,
  `name` varchar(191) NOT NULL,
  `unit` varchar(50) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ingredients`
--

INSERT INTO `ingredients` (`id`, `name`, `unit`, `created_at`) VALUES
(1, 'Fries', 'grams', '2025-11-24 20:15:05'),
(2, 'Cheese Powder', 'grams', '2025-11-24 20:15:05'),
(3, 'Sour & Cream Powder', 'grams', '2025-11-24 20:15:05'),
(4, 'BBQ Powder', 'grams', '2025-11-24 20:15:05'),
(5, 'Butter Cheese Powder', 'grams', '2025-11-24 20:15:05'),
(6, 'Honey Butter Powder', 'grams', '2025-11-24 20:15:05'),
(7, 'Hash Brown', 'pcs', '2025-11-25 00:40:44'),
(8, 'Nuggets', 'pcs', '2025-11-25 00:50:18'),
(9, 'Cheese Sticks', 'pcs', '2025-11-25 01:16:22'),
(10, 'Twister Fries', 'grams', '2025-11-25 01:23:45'),
(11, 'Mojos', 'grams', '2025-11-25 01:24:21'),
(12, 'Cheese', 'grams', '2025-11-25 02:14:49'),
(13, 'Ground Beef', 'grams', '2025-11-25 02:14:49'),
(14, 'Pita Bread', 'pcs', '2025-11-25 02:14:49'),
(15, 'Garlic Sauce', 'grams', '2025-11-25 02:19:15'),
(16, 'Frenchfry', 'pc', '2025-11-25 02:47:51'),
(17, 'Mozza', 'pc', '2025-11-25 02:48:02'),
(18, 'Cheesy', 'pc', '2025-11-25 02:48:20'),
(19, 'Mozza Ramyeon', 'pc', '2025-11-25 02:48:55'),
(21, 'Coffee Beans', 'g', '2025-11-25 03:45:41'),
(22, 'Sugar', 'g', '2025-11-25 03:45:41'),
(23, 'Coffee', 'g', '2025-11-25 03:48:08'),
(24, 'Vanilla', 'g', '2025-11-25 03:48:08'),
(25, 'Caramel', 'g', '2025-11-25 03:49:33'),
(26, 'Hazel Nut', 'g', '2025-11-25 03:51:00'),
(27, 'French Vanilla', 'g', '2025-11-25 03:57:11'),
(28, 'Condensed', 'g', '2025-11-25 03:59:15'),
(29, 'Full Cream', 'g', '2025-11-25 04:03:39'),
(30, 'Butter Cheese', 'grams', '2025-11-25 20:21:25'),
(31, 'Croffles', 'pcs', '2025-11-25 22:15:42'),
(32, 'Frosty Whip', 'grams', '2025-11-25 22:15:42'),
(33, 'Syrup', 'ml', '2025-11-25 22:28:43'),
(34, 'Croffle', 'pc', '2025-11-25 22:29:44'),
(35, 'Crushed Oreo', 'grams', '2025-11-25 22:32:13'),
(36, 'Chocolate Syrup', 'ml', '2025-11-25 22:32:13'),
(37, 'Matcha Syrup', 'ml', '2025-11-25 22:34:25'),
(38, 'Alacaope', 'grams', '2025-11-25 22:39:30'),
(39, 'Mango Syrup', 'ml', '2025-11-25 22:40:34'),
(40, 'Mango', 'grams', '2025-11-25 22:40:34'),
(41, 'Nutella Syrup', 'ml', '2025-11-25 22:41:39'),
(42, 'Banana', 'grams', '2025-11-25 22:41:39'),
(43, 'Caramel Syrup', 'ml', '2025-11-25 22:42:01'),
(44, 'Biscoff', 'pc', '2025-11-25 22:43:28'),
(45, 'Blueberry Jam', 'ml', '2025-11-25 22:44:08'),
(46, 'Strawberry Jam', 'ml', '2025-11-25 22:44:47'),
(47, 'Creamer', 'g', '2025-11-25 23:05:56'),
(48, 'Fructose', 'ml', '2025-11-25 23:05:56'),
(49, 'Large Cup', 'pc', '2025-11-25 23:11:17'),
(50, 'Regular Cup', 'pc', '2025-11-25 23:11:17'),
(51, 'Hazelnut', 'ml', '2025-11-25 23:33:36'),
(52, 'Hazelnot', 'ml', '2025-11-25 23:33:36'),
(53, 'Lemon', 'pc', '2025-11-26 01:25:23'),
(54, 'Water', 'ml', '2025-11-26 01:25:23'),
(55, 'Strawberry Syrup', 'ml', '2025-11-26 01:40:43'),
(56, 'Charcoal Syrup', 'ml', '2025-11-26 01:47:23'),
(57, 'Cucumber Syrup', 'ml', '2025-11-26 01:51:34'),
(58, 'Sugar-Free Powder', 'g', '2025-11-26 02:10:08'),
(59, 'Orange Syrup', 'ml', '2025-11-26 02:16:50'),
(60, 'Rasberry Syrup', 'ml', '2025-11-26 02:24:56'),
(61, 'Watermelon', 'pc', '2025-11-26 02:27:42'),
(62, 'Strawberry Popping Bobba', 'g', '2025-11-26 02:30:12'),
(63, 'Black Tea', 'ml', '2025-11-26 02:35:44'),
(64, 'Peach Syrup', 'ml', '2025-11-26 02:35:44'),
(65, 'Pearl', 'g', '2025-11-26 03:11:37'),
(66, 'Regular', 'pc', '2025-11-26 03:11:37'),
(67, 'Okinawa Powder', 'g', '2025-11-26 03:22:30'),
(68, 'Pearls', 'g', '2025-11-26 03:22:30'),
(69, 'Wintermelon Powder', 'g', '2025-11-26 03:30:46'),
(70, 'Chocolate Powder', 'g', '2025-11-26 03:35:10'),
(71, 'Oreo Powder', 'g', '2025-11-26 03:38:42'),
(72, 'Regular Cups', 'pc', '2025-11-26 03:42:42'),
(73, 'Caramel Powder', NULL, '2025-11-26 03:48:34'),
(74, 'Okinawa', 'g', '2025-11-26 03:49:32'),
(75, 'Wintermelon', 'g', '2025-11-26 03:49:59'),
(76, 'Chocolate', 'g', '2025-11-26 03:50:14'),
(77, 'Oreo', 'g', '2025-11-26 03:50:29'),
(78, 'Javachips', 'g', '2025-11-26 04:04:22'),
(79, 'Matcha', 'g', '2025-11-26 04:09:46'),
(80, 'Cheesecake', NULL, '2025-11-26 04:23:33'),
(81, 'Cream Cheese', NULL, '2025-11-26 04:30:03'),
(82, 'Nutella', 'g', '2025-11-26 04:35:09'),
(83, 'Strawberry', 'g', '2025-11-26 04:37:27'),
(84, 'Dulce', 'g', '2025-11-26 04:59:45'),
(85, 'White Chocolate', 'g', '2025-11-26 05:01:21'),
(86, 'Sea Salt', 'g', '2025-11-26 05:01:52'),
(87, 'Honey', 'ml', '2025-11-26 05:03:31'),
(88, 'Milk', 'ml', '2025-11-26 05:11:54'),
(89, 'Oatmilk', 'ml', '2025-11-26 05:18:12');

-- --------------------------------------------------------

--
-- Table structure for table `menuitem`
--

CREATE TABLE `menuitem` (
  `ItemID` int(11) NOT NULL,
  `CategoryID` int(11) DEFAULT NULL,
  `Name` varchar(100) NOT NULL,
  `Image` varchar(255) DEFAULT NULL,
  `Status` enum('Available','Unavailable') DEFAULT 'Available',
  `RegularPrice` decimal(10,2) DEFAULT NULL,
  `LargePrice` decimal(10,2) DEFAULT NULL,
  `Price` decimal(10,2) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `menuitem`
--

INSERT INTO `menuitem` (`ItemID`, `CategoryID`, `Name`, `Image`, `Status`, `RegularPrice`, `LargePrice`, `Price`) VALUES
(1, 1, 'Classic Iced Coffee', '1.png', 'Available', 70.00, 80.00, NULL),
(2, 1, 'Vanilla Iced Coffee', '2.png', 'Available', 80.00, 90.00, NULL),
(3, 1, 'Caramel Iced Coffee', '6.png', 'Available', 80.00, 90.00, NULL),
(4, 1, 'Hazelnut Iced Coffee', '4.png', 'Available', 80.00, 90.00, NULL),
(5, 1, 'French Vanilla Iced Coffee', '5.png', 'Available', 80.00, 90.00, NULL),
(6, 1, 'Iced Snow Coffee', '3.png', 'Available', 120.00, NULL, NULL),
(7, 1, 'Brewed Coffee', '7.png', 'Available', 60.00, NULL, NULL),
(8, 4, 'Platter # 1', 'PPFR1.png', 'Available', NULL, NULL, 120.00),
(9, 4, 'Platter # 2', 'PPFR2.png', 'Available', NULL, NULL, 160.00),
(10, 4, 'Platter # 3', 'PPFR3.png', 'Available', NULL, NULL, 210.00),
(11, 2, 'Classic Lemonade', '11.png', 'Available', 60.00, 70.00, NULL),
(12, 2, 'Strawberry Lemonade', '16.png', 'Available', 70.00, 80.00, NULL),
(13, 2, 'Charcoal Lemonade', '9.png', 'Available', 70.00, 80.00, NULL),
(14, 2, 'Cucumber Lemonade', '12.png', 'Available', 90.00, 100.00, NULL),
(15, 2, 'Sugar-Free Lemonade', '17.png', 'Available', 65.00, 75.00, NULL),
(16, 2, 'Citro Frutti', '10.png', 'Available', 80.00, NULL, NULL),
(17, 2, 'Mango Frutti', '13.png', 'Available', 80.00, NULL, NULL),
(18, 2, 'Punch Tropicale', '15.png', 'Available', 80.00, NULL, NULL),
(19, 2, 'Watermelon with Strawberry Popping Bobba', '18.png', 'Available', 100.00, NULL, NULL),
(20, 2, 'Peached Iced Tea', '14.png', 'Available', 100.00, NULL, NULL),
(21, 3, 'Classic Bubble', '23.png', 'Available', 90.00, 100.00, NULL),
(22, 3, 'Okinawa', '28.png', 'Available', 90.00, 100.00, NULL),
(23, 3, 'Wintermelon', '32.png', 'Available', 90.00, 100.00, NULL),
(24, 3, 'Chocolate', '22.png', 'Available', 90.00, 100.00, NULL),
(25, 3, 'Oreo', '31.png', 'Available', 90.00, 100.00, NULL),
(26, 3, 'Caramel', '21.png', 'Available', 90.00, 100.00, NULL),
(27, 3, 'Java Chip', '24.png', 'Available', 90.00, 100.00, NULL),
(28, 3, 'Matcha', '26.png', 'Available', 90.00, 100.00, NULL),
(29, 3, 'Oreo Cheesecake Overload', '29.png', 'Available', 140.00, NULL, NULL),
(30, 3, 'Oreo Cream Cheese', '30.png', 'Available', 130.00, NULL, NULL),
(33, 5, 'Americano', 'americano.png', 'Available', 90.00, NULL, NULL),
(34, 5, 'Spanish Latte', '46.png', 'Available', 170.00, NULL, NULL),
(35, 5, 'Sea Salt Honey', 'seasalthoney.png', 'Available', 170.00, NULL, NULL),
(36, 5, 'White Chocolate Mocha', 'wcm.png', 'Available', 180.00, NULL, NULL),
(37, 5, 'Dulce de Leche', 'dulce.png', 'Available', 180.00, NULL, NULL),
(38, 6, 'Pure Matcha Latte', '40.png', 'Available', 120.00, NULL, NULL),
(39, 6, 'Pure Matcha Oat Latte', '41.png', 'Available', 160.00, NULL, NULL),
(40, 6, 'Matcha Ichigo', '39.png', 'Available', 180.00, NULL, NULL),
(42, 8, 'Cheese Quesadillas', '68.png', 'Available', NULL, NULL, 120.00),
(43, 8, 'Beef Quesadillas', '67.png', 'Available', NULL, NULL, 130.00),
(45, 3, 'Matcha Cheesecake', 'matcha cheesecake.png', 'Available', 130.00, NULL, NULL),
(46, 3, 'Bobbatella', '20.png', 'Available', 130.00, NULL, NULL),
(47, 3, 'Meiji Apollo (Choco-Berry)', '27.png', 'Available', 130.00, NULL, NULL),
(48, 6, 'Specialty Matcha', 'specialty matcah.png', 'Available', 250.00, NULL, NULL),
(51, 7, 'Chicken Nuggets', '78.png', 'Available', NULL, NULL, 135.00),
(52, 7, 'Twister Fries', '81.png', 'Available', NULL, NULL, 100.00),
(53, 7, 'Mojos', '82.png', 'Available', NULL, NULL, 100.00),
(54, 9, 'Frenchfry', '70.png', 'Available', NULL, NULL, 130.00),
(55, 9, 'Mozza', '72.png', 'Available', NULL, NULL, 135.00),
(56, 9, 'Chessy', '71.png', 'Available', NULL, NULL, 135.00),
(57, 9, 'Mozza Ramyeon', '73.png', 'Available', NULL, NULL, 145.00),
(58, 10, 'Plain Croffle', '54.png', 'Available', NULL, NULL, 100.00),
(59, 10, 'Croffle With Syrup', '57.png', 'Available', NULL, NULL, 110.00),
(60, 10, 'Croffle With Whipped Cream & Syrup', '58.png', 'Available', NULL, NULL, 120.00),
(61, 10, 'Oreo Croffle', '55.png', 'Available', NULL, NULL, 150.00),
(62, 10, 'Matcha Croffle', '64.png', 'Available', NULL, NULL, 150.00),
(63, 10, 'Alcapone Croffle', '56.png', 'Available', NULL, NULL, 150.00),
(64, 10, 'Mango Graham Croffle', '63.png', 'Available', NULL, NULL, 150.00),
(65, 10, 'Banana Nutella Croffle', '59.png', 'Available', NULL, NULL, 160.00),
(66, 10, 'Biscoff Croffle', '60.png', 'Available', NULL, NULL, 160.00),
(68, 10, 'Blueberry Croffle', '62.png', 'Available', NULL, NULL, 150.00),
(69, 10, 'Strawberry Croffle', '61.png', 'Available', NULL, NULL, 150.00),
(70, 7, 'Fries', '98.png', 'Available', 70.00, 90.00, NULL),
(71, 7, 'Hash Brown', '75.png', 'Available', NULL, NULL, 70.00),
(72, 7, 'Cheese Sticks', '10pcs.png', 'Available', NULL, NULL, 60.00),
(73, 9, 'sdas', '', 'Available', NULL, NULL, 31.00);

-- --------------------------------------------------------

--
-- Table structure for table `menuitemingredients`
--

CREATE TABLE `menuitemingredients` (
  `id` int(11) NOT NULL,
  `item_id` int(11) NOT NULL,
  `ingredient_id` int(11) DEFAULT NULL,
  `ingredient_name` varchar(191) DEFAULT NULL,
  `size` varchar(50) DEFAULT NULL,
  `quantity_per_serving` varchar(100) DEFAULT NULL,
  `unit` varchar(50) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `menuitemingredients`
--

INSERT INTO `menuitemingredients` (`id`, `item_id`, `ingredient_id`, `ingredient_name`, `size`, `quantity_per_serving`, `unit`, `created_at`) VALUES
(39, 51, 8, 'Nuggets', NULL, '5', 'pcs', '2025-11-25 01:19:11'),
(40, 71, 7, 'Hash Brown', '2pcs', '2', 'pcs', '2025-11-25 01:19:15'),
(41, 71, 7, 'Hash Brown', '3pcs', '3', 'pcs', '2025-11-25 01:19:15'),
(42, 72, 9, 'Cheese Sticks', '10pcs', '10', 'pcs', '2025-11-25 01:19:28'),
(43, 72, 9, 'Cheese Sticks', '15pcs', '15', 'pcs', '2025-11-25 01:19:28'),
(56, 70, 1, 'Fries', 'regular', '60', 'grams', '2025-11-25 01:20:30'),
(57, 70, 1, 'Fries', 'large', '100', 'grams', '2025-11-25 01:20:30'),
(58, 70, 2, 'Cheese Powder', 'regular', '2', 'grams', '2025-11-25 01:20:30'),
(59, 70, 3, 'Sour & Cream Powder', 'regular', '2', 'grams', '2025-11-25 01:20:30'),
(60, 70, 4, 'BBQ Powder', 'regular', '2', 'grams', '2025-11-25 01:20:30'),
(61, 70, 5, 'Butter Cheese Powder', 'regular', '2', 'grams', '2025-11-25 01:20:30'),
(62, 70, 6, 'Honey Butter Powder', 'regular', '2', 'grams', '2025-11-25 01:20:30'),
(63, 70, 2, 'Cheese Powder', 'large', '3', 'grams', '2025-11-25 01:20:30'),
(64, 70, 3, 'Sour & Cream Powder', 'large', '3', 'grams', '2025-11-25 01:20:30'),
(65, 70, 4, 'BBQ Powder', 'large', '3', 'grams', '2025-11-25 01:20:30'),
(66, 70, 5, 'Butter Cheese Powder', 'large', '3', 'grams', '2025-11-25 01:20:30'),
(67, 70, 6, 'Honey Butter Powder', 'large', '3', 'grams', '2025-11-25 01:20:30'),
(68, 52, 10, 'Twister Fries', NULL, '5', 'grams', '2025-11-25 01:23:45'),
(69, 53, 11, 'Mojos', NULL, '5', 'grams', '2025-11-25 01:24:21'),
(89, 42, 12, 'Cheese', NULL, '50', 'grams', '2025-11-25 02:21:02'),
(90, 42, 14, 'Pita Bread', NULL, '2', 'pcs', '2025-11-25 02:21:02'),
(91, 42, 15, 'Garlic Sauce', NULL, '2', 'grams', '2025-11-25 02:21:02'),
(92, 42, 1, 'Fries', NULL, '50', 'grams', '2025-11-25 02:21:02'),
(93, 43, 13, 'Ground Beef', NULL, '30', 'grams', '2025-11-25 02:21:07'),
(94, 43, 14, 'Pita Bread', NULL, '2', 'pcs', '2025-11-25 02:21:07'),
(95, 43, 15, 'Garlic Sauce', NULL, '2', 'grams', '2025-11-25 02:21:07'),
(96, 43, 1, 'Fries', NULL, '50', 'grams', '2025-11-25 02:21:07'),
(97, 54, 16, 'Frenchfry', NULL, '1', 'pc', '2025-11-25 02:47:51'),
(98, 55, 17, 'Mozza', NULL, '1', 'pc', '2025-11-25 02:48:02'),
(101, 56, 18, 'Cheesy', NULL, '1', 'pc', '2025-11-25 03:24:21'),
(102, 57, 19, 'Mozza Ramyeon', NULL, '1', 'pc', '2025-11-25 03:26:46'),
(214, 8, 1, 'Fries', NULL, '50', 'g', '2025-11-25 20:21:25'),
(215, 8, 7, 'Hash Brown', NULL, '1', 'pc', '2025-11-25 20:21:25'),
(216, 8, 9, 'Cheese Sticks', NULL, '5', 'pcs', '2025-11-25 20:21:25'),
(217, 8, 2, 'Cheese Powder', NULL, '2', 'grams', '2025-11-25 20:21:25'),
(218, 8, 4, 'BBQ Powder', NULL, '2', 'grams', '2025-11-25 20:21:25'),
(219, 8, 3, 'Sour & Cream Powder', NULL, '2', 'grams', '2025-11-25 20:21:25'),
(220, 8, 30, 'Butter Cheese', NULL, '2', 'grams', '2025-11-25 20:21:25'),
(221, 9, 1, 'Fries', NULL, '50', 'grams', '2025-11-25 20:23:21'),
(222, 9, 7, 'Hash Brown', NULL, '2', 'pcs', '2025-11-25 20:23:21'),
(223, 9, 9, 'Cheese Sticks', NULL, '10', 'pcs', '2025-11-25 20:23:21'),
(224, 9, 2, 'Cheese Powder', NULL, '2', 'grams', '2025-11-25 20:23:21'),
(225, 9, 3, 'Sour & Cream Powder', NULL, '2', 'grams', '2025-11-25 20:23:21'),
(226, 9, 4, 'BBQ Powder', NULL, '2', 'grams', '2025-11-25 20:23:21'),
(227, 9, 6, 'Honey Butter Powder', NULL, '2', 'grams', '2025-11-25 20:23:21'),
(228, 10, 1, 'Fries', NULL, '10', 'g', '2025-11-25 20:49:28'),
(229, 10, 7, 'Hash Brown', NULL, '2', 'pcs', '2025-11-25 20:49:28'),
(230, 10, 9, 'Cheese Sticks', NULL, '10', 'pcs', '2025-11-25 20:49:28'),
(231, 10, 8, 'Nuggets', NULL, '3', 'pcs', '2025-11-25 20:49:28'),
(232, 10, 2, 'Cheese Powder', NULL, '2', 'grams', '2025-11-25 20:49:28'),
(233, 10, 3, 'Sour & Cream Powder', NULL, '2', 'grams', '2025-11-25 20:49:28'),
(234, 10, 4, 'BBQ Powder', NULL, '2', 'grams', '2025-11-25 20:49:28'),
(235, 10, 6, 'Honey Butter Powder', NULL, '2', 'grams', '2025-11-25 20:49:28'),
(255, 58, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:35:42'),
(256, 58, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:35:42'),
(263, 62, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:36:05'),
(264, 62, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:36:05'),
(265, 62, 37, 'Matcha Syrup', NULL, '10', 'ml', '2025-11-25 22:36:05'),
(267, 63, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:39:30'),
(268, 63, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:39:30'),
(269, 63, 36, 'Chocolate Syrup', NULL, '10', 'ml', '2025-11-25 22:39:30'),
(270, 63, 38, 'Alacaope', NULL, '3', 'grams', '2025-11-25 22:39:30'),
(271, 64, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:40:34'),
(272, 64, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:40:34'),
(273, 64, 39, 'Mango Syrup', NULL, '10', 'ml', '2025-11-25 22:40:34'),
(274, 64, 40, 'Mango', NULL, '3', 'grams', '2025-11-25 22:40:34'),
(275, 65, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:41:39'),
(276, 65, 41, 'Nutella Syrup', NULL, '10', 'ml', '2025-11-25 22:41:39'),
(277, 65, 42, 'Banana', NULL, '5', 'grams', '2025-11-25 22:41:39'),
(278, 60, 34, 'Croffle', NULL, '1', 'pc', '2025-11-25 22:42:01'),
(279, 60, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:42:01'),
(280, 60, 43, 'Caramel Syrup', NULL, '10', 'ml', '2025-11-25 22:42:01'),
(281, 66, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:43:28'),
(282, 66, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:43:28'),
(283, 66, 43, 'Caramel Syrup', NULL, '10', 'ml', '2025-11-25 22:43:28'),
(284, 66, 44, 'Biscoff', NULL, '1', 'pc', '2025-11-25 22:43:28'),
(285, 68, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:44:08'),
(286, 68, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:44:08'),
(287, 68, 45, 'Blueberry Jam', NULL, '10', 'ml', '2025-11-25 22:44:08'),
(288, 69, 31, 'Croffles', NULL, '1', 'pc', '2025-11-25 22:44:47'),
(289, 69, 32, 'Frosty Whip', NULL, '5', 'grams', '2025-11-25 22:44:47'),
(290, 69, 46, 'Strawberry Jam', NULL, '10', 'ml', '2025-11-25 22:44:47'),
(316, 2, 23, 'Coffee', 'regular', '10', 'g', '2025-11-25 23:24:47'),
(317, 2, 24, 'Vanilla', 'regular', '15', 'ml', '2025-11-25 23:24:47'),
(318, 2, 48, 'Fructose', 'regular', '10', 'ml', '2025-11-25 23:24:47'),
(319, 2, 47, 'Creamer', 'regular', '8', 'g', '2025-11-25 23:24:47'),
(320, 2, 23, 'Coffee', 'regular', '15', 'g', '2025-11-25 23:24:47'),
(321, 2, 24, 'Vanilla', 'regular', '20', 'ml', '2025-11-25 23:24:47'),
(322, 2, 48, 'Fructose', 'regular', '13', 'ml', '2025-11-25 23:24:47'),
(323, 2, 47, 'Creamer', 'regular', '10', 'g', '2025-11-25 23:24:47'),
(324, 2, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-25 23:24:47'),
(325, 2, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-25 23:24:47'),
(326, 1, 23, 'Coffee', 'regular', '15', 'g', '2025-11-25 23:24:55'),
(327, 1, 47, 'Creamer', 'regular', '8', 'g', '2025-11-25 23:24:55'),
(328, 1, 48, 'Fructose', 'regular', '10', 'ml', '2025-11-25 23:24:55'),
(329, 1, 23, 'Coffee', 'large', '20', 'g', '2025-11-25 23:24:55'),
(330, 1, 47, 'Creamer', 'large', '10', 'g', '2025-11-25 23:24:55'),
(331, 1, 48, 'Fructose', 'large', '13', 'ml', '2025-11-25 23:24:55'),
(332, 1, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-25 23:24:55'),
(333, 1, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-25 23:24:55'),
(334, 3, 23, 'Coffee', 'regular', '10', 'g', '2025-11-25 23:29:07'),
(335, 3, 25, 'Caramel', 'regular', '15', 'ml', '2025-11-25 23:29:07'),
(336, 3, 48, 'Fructose', 'regular', '10', 'ml', '2025-11-25 23:29:07'),
(337, 3, 47, 'Creamer', 'regular', '8', 'g', '2025-11-25 23:29:07'),
(338, 3, 23, 'Coffee', 'large', '15', 'g', '2025-11-25 23:29:07'),
(339, 3, 25, 'Caramel', 'large', '20', 'ml', '2025-11-25 23:29:07'),
(340, 3, 48, 'Fructose', 'large', '13', 'ml', '2025-11-25 23:29:07'),
(341, 3, 47, 'Creamer', 'large', '10', 'g', '2025-11-25 23:29:07'),
(342, 3, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-25 23:29:07'),
(343, 3, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-25 23:29:07'),
(378, 6, 23, 'Coffee', 'regular', '10', 'g', '2025-11-26 00:08:45'),
(379, 6, 47, 'Creamer', 'regular', '15', 'g', '2025-11-26 00:08:45'),
(380, 6, 48, 'Fructose', 'regular', '10', 'ml', '2025-11-26 00:08:45'),
(381, 6, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 00:08:45'),
(392, 4, 23, 'Coffee', 'regular', '10', 'g', '2025-11-26 00:09:25'),
(393, 4, 51, 'Hazelnut', 'regular', '15', 'ml', '2025-11-26 00:09:25'),
(394, 4, 48, 'Fructose', 'regular', '10', 'ml', '2025-11-26 00:09:25'),
(395, 4, 47, 'Creamer', 'regular', '8', 'g', '2025-11-26 00:09:25'),
(396, 4, 23, 'Coffee', 'large', '15', 'g', '2025-11-26 00:09:25'),
(397, 4, 51, 'Hazelnut', 'large', '20', 'ml', '2025-11-26 00:09:25'),
(398, 4, 48, 'Fructose', 'large', '13', 'ml', '2025-11-26 00:09:25'),
(399, 4, 47, 'Creamer', 'large', '10', 'g', '2025-11-26 00:09:25'),
(400, 4, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 00:09:25'),
(401, 4, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 00:09:25'),
(406, 11, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 01:25:23'),
(407, 11, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 01:25:23'),
(408, 11, 53, 'Lemon', 'regular', '0.25', 'pc', '2025-11-26 01:25:23'),
(409, 11, 53, 'Lemon', 'large', '0.5', 'pc', '2025-11-26 01:25:23'),
(410, 11, 54, 'Water', 'large', '250', 'ml', '2025-11-26 01:25:23'),
(411, 11, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 01:25:23'),
(412, 11, 48, 'Fructose', 'large', '30', 'ml', '2025-11-26 01:25:23'),
(413, 11, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 01:25:23'),
(418, 12, 53, 'Lemon', 'large', '0.5', 'pc', '2025-11-26 01:44:02'),
(419, 12, 53, 'Lemon', 'regular', '0.25', 'pc', '2025-11-26 01:44:02'),
(420, 12, 55, 'Strawberry Syrup', 'large', '35', 'ml', '2025-11-26 01:44:02'),
(421, 12, 55, 'Strawberry Syrup', 'regular', '25', 'ml', '2025-11-26 01:44:02'),
(422, 12, 48, 'Fructose', 'large', '30', 'ml', '2025-11-26 01:44:02'),
(423, 12, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 01:44:02'),
(424, 12, 54, 'Water', 'large', '250', 'ml', '2025-11-26 01:44:02'),
(425, 12, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 01:44:02'),
(426, 12, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 01:44:02'),
(427, 12, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 01:44:02'),
(428, 13, 53, 'Lemon', 'large', '0.5', 'pc', '2025-11-26 01:47:23'),
(429, 13, 53, 'Lemon', 'regular', '0.25', 'pc', '2025-11-26 01:47:23'),
(430, 13, 56, 'Charcoal Syrup', 'large', '35', 'ml', '2025-11-26 01:47:23'),
(431, 13, 56, 'Charcoal Syrup', 'regular', '25', 'ml', '2025-11-26 01:47:23'),
(432, 13, 48, 'Fructose', 'large', '30', 'ml', '2025-11-26 01:47:23'),
(433, 13, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 01:47:23'),
(434, 13, 54, 'Water', 'large', '250', 'ml', '2025-11-26 01:47:23'),
(435, 13, 48, 'Fructose', 'regular', '180', 'ml', '2025-11-26 01:47:23'),
(436, 13, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 01:47:23'),
(437, 13, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 01:47:23'),
(444, 14, 53, 'Lemon', 'large', '0.5', 'pc', '2025-11-26 01:59:24'),
(445, 14, 53, 'Lemon', 'regular', '0.25', 'pc', '2025-11-26 01:59:24'),
(446, 14, 57, 'Cucumber Syrup', 'large', '35', 'ml', '2025-11-26 01:59:24'),
(447, 14, 57, 'Cucumber Syrup', 'regular', '25', 'ml', '2025-11-26 01:59:24'),
(448, 14, 48, 'Fructose', 'large', '30', 'ml', '2025-11-26 01:59:24'),
(449, 14, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 01:59:24'),
(450, 14, 54, 'Water', 'large', '250', 'ml', '2025-11-26 01:59:24'),
(451, 14, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 01:59:24'),
(452, 14, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 01:59:24'),
(453, 14, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 01:59:24'),
(454, 15, 53, 'Lemon', 'large', '0.5', 'pc', '2025-11-26 02:10:08'),
(455, 15, 53, 'Lemon', 'regular', '0.25', 'pc', '2025-11-26 02:10:08'),
(456, 15, 58, 'Sugar-Free Powder', 'large', '25', 'g', '2025-11-26 02:10:08'),
(457, 15, 58, 'Sugar-Free Powder', 'regular', '18', 'g', '2025-11-26 02:10:08'),
(458, 15, 54, 'Water', 'large', '250', 'ml', '2025-11-26 02:10:08'),
(459, 15, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 02:10:08'),
(460, 15, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 02:10:08'),
(461, 15, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:10:08'),
(467, 5, 23, 'Coffee', 'regular', '10', 'g', '2025-11-26 02:18:42'),
(468, 5, 27, 'French Vanilla', 'regular', '15', 'ml', '2025-11-26 02:18:42'),
(469, 5, 48, 'Fructose', 'regular', '10', 'ml', '2025-11-26 02:18:42'),
(470, 5, 47, 'Creamer', 'regular', '8', 'g', '2025-11-26 02:18:42'),
(471, 5, 23, 'Coffee', 'large', '15', 'g', '2025-11-26 02:18:42'),
(472, 5, 27, 'French Vanilla', 'large', '20', 'ml', '2025-11-26 02:18:42'),
(473, 5, 48, 'Fructose', 'large', '13', 'ml', '2025-11-26 02:18:42'),
(474, 5, 47, 'Creamer', 'large', '10', 'g', '2025-11-26 02:18:42'),
(475, 5, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 02:18:42'),
(476, 5, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:18:42'),
(477, 7, 23, 'Coffee', 'regular', '25', 'g', '2025-11-26 02:19:32'),
(478, 7, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:19:32'),
(479, 16, 59, 'Orange Syrup', 'regular', '25', 'ml', '2025-11-26 02:20:25'),
(480, 16, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 02:20:25'),
(481, 16, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 02:20:25'),
(482, 16, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:20:25'),
(483, 17, 39, 'Mango Syrup', 'regular', '25', 'ml', '2025-11-26 02:21:26'),
(484, 17, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 02:21:26'),
(485, 17, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 02:21:26'),
(486, 17, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:21:26'),
(487, 18, 39, 'Mango Syrup', 'regular', '6', 'ml', '2025-11-26 02:24:56'),
(488, 18, 59, 'Orange Syrup', 'regular', '6', 'ml', '2025-11-26 02:24:56'),
(489, 18, 60, 'Rasberry Syrup', 'regular', '6', 'ml', '2025-11-26 02:24:56'),
(490, 18, 55, 'Strawberry Syrup', 'regular', '7', 'ml', '2025-11-26 02:24:56'),
(491, 18, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 02:24:56'),
(492, 18, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 02:24:56'),
(493, 18, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:24:56'),
(495, 19, 61, 'Watermelon', 'regular', '0.1', 'pc', '2025-11-26 02:30:12'),
(496, 19, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 02:30:12'),
(497, 19, 54, 'Water', 'regular', '180', 'ml', '2025-11-26 02:30:12'),
(498, 19, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:30:12'),
(499, 19, 62, 'Strawberry Popping Bobba', 'regular', '5', 'g', '2025-11-26 02:30:12'),
(500, 20, 63, 'Black Tea', 'regular', '60', 'ml', '2025-11-26 02:35:44'),
(501, 20, 64, 'Peach Syrup', 'regular', '25', 'ml', '2025-11-26 02:35:44'),
(502, 20, 48, 'Fructose', 'regular', '20', 'ml', '2025-11-26 02:35:44'),
(503, 20, 54, 'Water', 'regular', '120', 'ml', '2025-11-26 02:35:44'),
(504, 20, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 02:35:44'),
(528, 21, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 03:22:54'),
(529, 21, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 03:22:54'),
(530, 21, 47, 'Creamer', 'large', '35', 'g', '2025-11-26 03:22:54'),
(531, 21, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 03:22:54'),
(532, 21, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 03:22:54'),
(533, 21, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 03:22:54'),
(534, 21, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 03:22:54'),
(535, 21, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 03:22:54'),
(536, 21, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 03:22:54'),
(537, 21, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 03:22:54'),
(610, 22, 74, 'Okinawa', 'large', '35', 'g', '2025-11-26 03:49:44'),
(611, 22, 74, 'Okinawa', 'regular', '25', 'g', '2025-11-26 03:49:44'),
(612, 22, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 03:49:44'),
(613, 22, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 03:49:44'),
(614, 22, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 03:49:44'),
(615, 22, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 03:49:44'),
(616, 22, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 03:49:44'),
(617, 22, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 03:49:44'),
(618, 22, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 03:49:44'),
(619, 22, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 03:49:44'),
(620, 23, 75, 'Wintermelon', 'large', '35', 'g', '2025-11-26 03:49:59'),
(621, 23, 75, 'Wintermelon', 'regular', '25', 'g', '2025-11-26 03:49:59'),
(622, 23, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 03:49:59'),
(623, 23, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 03:49:59'),
(624, 23, 47, 'Creamer', 'large', '35', 'g', '2025-11-26 03:49:59'),
(625, 23, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 03:49:59'),
(626, 23, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 03:49:59'),
(627, 23, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 03:49:59'),
(628, 23, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 03:49:59'),
(629, 23, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 03:49:59'),
(630, 23, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 03:49:59'),
(631, 23, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 03:49:59'),
(632, 24, 76, 'Chocolate', 'large', '35', 'g', '2025-11-26 03:50:14'),
(633, 24, 76, 'Chocolate', 'regular', '25', 'g', '2025-11-26 03:50:14'),
(634, 24, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 03:50:14'),
(635, 24, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 03:50:14'),
(636, 24, 47, 'Creamer', 'large', '35', 'g', '2025-11-26 03:50:14'),
(637, 24, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 03:50:14'),
(638, 24, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 03:50:14'),
(639, 24, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 03:50:14'),
(640, 24, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 03:50:14'),
(641, 24, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 03:50:14'),
(642, 24, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 03:50:14'),
(643, 24, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 03:50:14'),
(644, 25, 77, 'Oreo', 'large', '35', 'g', '2025-11-26 03:50:29'),
(645, 25, 77, 'Oreo', 'regular', '25', 'g', '2025-11-26 03:50:29'),
(646, 25, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 03:50:29'),
(647, 25, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 03:50:29'),
(648, 25, 47, 'Creamer', 'large', '35', 'g', '2025-11-26 03:50:29'),
(649, 25, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 03:50:29'),
(650, 25, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 03:50:29'),
(651, 25, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 03:50:29'),
(652, 25, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 03:50:29'),
(653, 25, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 03:50:29'),
(654, 25, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 03:50:29'),
(655, 25, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 03:50:29'),
(664, 26, 25, 'Caramel', 'large', '35', 'g', '2025-11-26 03:57:07'),
(665, 26, 25, 'Caramel', 'regular', '25', 'g', '2025-11-26 03:57:07'),
(666, 26, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 03:57:07'),
(667, 26, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 03:57:07'),
(668, 26, 47, 'Creamer', 'large', '35', 'g', '2025-11-26 03:57:07'),
(669, 26, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 03:57:07'),
(670, 26, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 03:57:07'),
(671, 26, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 03:57:07'),
(672, 26, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 03:57:07'),
(673, 26, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 03:57:07'),
(674, 26, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 03:57:07'),
(675, 26, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 03:57:07'),
(676, 27, 78, 'Javachips', 'large', '35', 'g', '2025-11-26 04:04:22'),
(677, 27, 78, 'Javachips', 'regular', '25', 'g', '2025-11-26 04:04:22'),
(678, 27, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 04:04:22'),
(679, 27, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:04:22'),
(680, 27, 47, 'Creamer', 'large', '35', 'g', '2025-11-26 04:04:22'),
(681, 27, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 04:04:22'),
(682, 27, 48, 'Fructose', 'large', '20', 'ml', '2025-11-26 04:04:22'),
(683, 27, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 04:04:22'),
(684, 27, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 04:04:22'),
(685, 27, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:04:22'),
(686, 27, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 04:04:22'),
(687, 27, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:04:22'),
(688, 28, 79, 'Matcha', 'large', '35', 'g', '2025-11-26 04:09:46'),
(689, 28, 79, 'Matcha', 'regular', '25', 'g', '2025-11-26 04:09:46'),
(690, 28, 63, 'Black Tea', 'large', '150', 'ml', '2025-11-26 04:09:46'),
(691, 28, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:09:46'),
(692, 28, 48, 'Fructose', 'large', '20', 'g', '2025-11-26 04:09:46'),
(693, 28, 48, 'Fructose', 'regular', '15', 'g', '2025-11-26 04:09:46'),
(694, 28, 68, 'Pearls', 'large', '8', 'g', '2025-11-26 04:09:46'),
(695, 28, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:09:46'),
(696, 28, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:09:46'),
(697, 28, 49, 'Large Cup', 'large', '1', 'pc', '2025-11-26 04:09:46'),
(708, 61, 34, 'Croffle', NULL, '1', 'pc', '2025-11-26 04:26:51'),
(709, 61, 35, 'Crushed Oreo', NULL, '5', 'g', '2025-11-26 04:26:51'),
(710, 61, 36, 'Chocolate Syrup', NULL, '10', 'ml', '2025-11-26 04:26:51'),
(711, 29, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:27:18'),
(712, 29, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 04:27:18'),
(713, 29, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 04:27:18'),
(714, 29, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:27:18'),
(715, 29, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:27:18'),
(716, 29, 35, 'Crushed Oreo', 'regular', '5', 'g', '2025-11-26 04:27:18'),
(717, 29, 80, 'Cheesecake', 'regular', '3', 'g', '2025-11-26 04:27:18'),
(725, 30, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:31:02'),
(726, 30, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 04:31:02'),
(727, 30, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 04:31:02'),
(728, 30, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:31:02'),
(729, 30, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:31:02'),
(730, 30, 35, 'Crushed Oreo', 'regular', '5', 'g', '2025-11-26 04:31:02'),
(731, 30, 81, 'Cream Cheese', 'regular', '3', 'g', '2025-11-26 04:31:02'),
(738, 45, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:33:17'),
(739, 45, 79, 'Matcha', 'regular', '25', 'g', '2025-11-26 04:33:17'),
(740, 45, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 04:33:17'),
(741, 45, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:33:17'),
(742, 45, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:33:17'),
(743, 45, 80, 'Cheesecake', 'regular', '3', 'g', '2025-11-26 04:33:17'),
(744, 46, 82, 'Nutella', 'regular', '25', 'g', '2025-11-26 04:35:09'),
(745, 46, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:35:09'),
(746, 46, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 04:35:09'),
(747, 46, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 04:35:09'),
(748, 46, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:35:09'),
(749, 46, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:35:09'),
(750, 47, 83, 'Strawberry', 'regular', '25', 'g', '2025-11-26 04:37:27'),
(751, 47, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:37:27'),
(752, 47, 47, 'Creamer', 'regular', '25', 'g', '2025-11-26 04:37:27'),
(753, 47, 48, 'Fructose', 'regular', '15', 'ml', '2025-11-26 04:37:27'),
(754, 47, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 04:37:27'),
(755, 47, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:37:27'),
(756, 37, 84, 'Dulce', 'regular', '25', 'g', '2025-11-26 04:59:45'),
(757, 37, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 04:59:45'),
(758, 37, 47, 'Creamer', 'regular', '15', 'g', '2025-11-26 04:59:45'),
(759, 37, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 04:59:45'),
(760, 37, 48, 'Fructose', 'regular', '5', 'ml', '2025-11-26 04:59:45'),
(761, 36, 85, 'White Chocolate', 'regular', '25', 'g', '2025-11-26 05:01:21'),
(762, 36, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 05:01:21'),
(763, 36, 47, 'Creamer', 'regular', '15', 'g', '2025-11-26 05:01:21'),
(764, 36, 48, 'Fructose', 'regular', '5', 'g', '2025-11-26 05:01:21'),
(765, 36, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:01:21'),
(774, 34, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 05:05:05'),
(775, 34, 47, 'Creamer', 'regular', '15', 'g', '2025-11-26 05:05:05'),
(776, 34, 48, 'Fructose', 'regular', '5', 'ml', '2025-11-26 05:05:05'),
(777, 34, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:05:05'),
(778, 35, 86, 'Sea Salt', 'regular', '25', 'g', '2025-11-26 05:05:27'),
(779, 35, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 05:05:27'),
(780, 35, 47, 'Creamer', 'regular', '15', 'g', '2025-11-26 05:05:27'),
(781, 35, 48, 'Fructose', 'regular', '5', 'ml', '2025-11-26 05:05:27'),
(782, 35, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:05:27'),
(783, 35, 87, 'Honey', 'regular', '2', 'ml', '2025-11-26 05:05:27'),
(784, 35, 68, 'Pearls', 'regular', '5', 'g', '2025-11-26 05:05:27'),
(785, 33, 63, 'Black Tea', 'regular', '120', 'ml', '2025-11-26 05:06:45'),
(786, 33, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:06:45'),
(790, 38, 79, 'Matcha', 'regular', '25', 'g', '2025-11-26 05:17:23'),
(791, 38, 88, 'Milk', 'regular', '120', 'ml', '2025-11-26 05:17:23'),
(792, 38, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:17:23'),
(793, 39, 79, 'Matcha', 'regular', '25', 'g', '2025-11-26 05:18:12'),
(794, 39, 89, 'Oatmilk', 'regular', '120', 'ml', '2025-11-26 05:18:12'),
(795, 39, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:18:12'),
(798, 40, 79, 'Matcha', 'regular', '25', 'g', '2025-11-26 05:19:52'),
(799, 40, 88, 'Milk', 'regular', '120', 'ml', '2025-11-26 05:19:52'),
(800, 40, 46, 'Strawberry Jam', 'regular', '5', 'g', '2025-11-26 05:19:52'),
(801, 40, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:19:52'),
(802, 48, 50, 'Regular Cup', 'regular', '1', 'pc', '2025-11-26 05:21:10'),
(803, 48, 79, 'Matcha', 'regular', '25', 'g', '2025-11-26 05:21:10'),
(804, 48, 88, 'Milk', 'regular', '120', 'ml', '2025-11-26 05:21:10'),
(805, 48, 33, 'Syrup', NULL, '5', 'ml', '2025-11-26 05:21:10'),
(806, 59, 31, 'Croffles', NULL, '1', 'pc', '2025-11-26 05:21:18'),
(807, 59, 33, 'Syrup', NULL, '10', 'ml', '2025-11-26 05:21:18');

-- --------------------------------------------------------

--
-- Table structure for table `orders`
--

CREATE TABLE `orders` (
  `id` int(11) NOT NULL,
  `CustomerRegistrationID` int(11) DEFAULT NULL,
  `order_number` varchar(64) NOT NULL,
  `total_amount` decimal(10,2) NOT NULL,
  `payment_method` varchar(64) DEFAULT NULL,
  `source` varchar(32) DEFAULT NULL,
  `kiosk_number` varchar(64) DEFAULT NULL,
  `staff_id` varchar(64) DEFAULT NULL,
  `staff_name` varchar(128) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `delivery_status` enum('Pending','Processing','Out for Delivery','Delivered','Cancelled') DEFAULT NULL,
  `delivery_fee` decimal(10,2) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `customer_rating` tinyint(1) DEFAULT NULL,
  `customer_review` text DEFAULT NULL,
  `rating_timestamp` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `orders`
--

INSERT INTO `orders` (`id`, `CustomerRegistrationID`, `order_number`, `total_amount`, `payment_method`, `source`, `kiosk_number`, `staff_id`, `staff_name`, `created_at`, `delivery_status`, `delivery_fee`, `notes`, `customer_rating`, `customer_review`, `rating_timestamp`) VALUES
(63, NULL, '211125-063', 520.00, 'cash', 'kiosk', '21112501', '12', 'Mi Amore Staff AKV', '2025-11-21 15:44:40', NULL, NULL, NULL, NULL, NULL, NULL),
(64, 6, 'DEL-211125-02', 555.00, 'cash_on_delivery', 'delivery', NULL, '12', 'Mi Amore Staff AKV', '2025-11-21 08:47:38', '', 35.00, '', 5, 'hehe', '2025-11-21 15:53:30'),
(65, 9, 'DEL-211125-03', 345.00, 'gcash', 'delivery', NULL, '11', 'Mi Amore Staff RJA', '2025-11-21 09:04:13', 'Delivered', 35.00, '', 4, '', '2025-11-21 16:19:00'),
(66, 9, 'DEL-211125-04', 685.00, 'gcash', 'delivery', NULL, '13', 'Mi Amore Staff NGG', '2025-11-21 09:26:34', 'Delivered', 35.00, '', 1, 'panget', '2025-11-21 16:26:50'),
(67, 8, 'DEL-211125-16', 455.00, 'gcash', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-21 11:23:50', 'Delivered', 35.00, '', 5, 'napakalupet naman', '2025-11-21 19:24:12'),
(68, 11, 'DEL-211125-15', 85.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-21 11:25:35', 'Delivered', 25.00, '', 5, 'Sarap ng milktea nyo guys', '2025-11-21 19:26:06'),
(69, 8, 'DEL-211125-13', 180.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-21 15:13:38', 'Delivered', 35.00, '', NULL, NULL, NULL),
(70, 11, 'DEL-211125-05', 295.00, 'cash_on_delivery', 'delivery', NULL, '12', 'Mi Amore Staff AKV', '2025-11-21 15:23:22', 'Delivered', 25.00, '', NULL, NULL, NULL),
(71, 9, 'DEL-211125-08', 900.00, 'gcash', 'delivery', NULL, '12', 'Mi Amore Staff AKV', '2025-11-21 15:23:55', 'Delivered', 35.00, '', NULL, NULL, NULL),
(72, 12, 'DEL-211125-17', 450.00, 'gcash', 'delivery', NULL, '12', 'Mi Amore Staff AKV', '2025-11-21 15:27:53', 'Delivered', 0.00, '', NULL, NULL, NULL),
(73, NULL, '241125-073', 70.00, 'cash', 'kiosk', '24112501', '12', 'Mi Amore Staff AKV', '2025-11-24 22:27:21', NULL, NULL, NULL, NULL, NULL, NULL),
(74, NULL, '241125-074', 70.00, 'cash', 'kiosk', '24112502', '12', 'Mi Amore Staff AKV', '2025-11-24 22:36:32', NULL, NULL, NULL, NULL, NULL, NULL),
(75, NULL, '241125-075', 70.00, 'cash', 'kiosk', '24112503', '12', 'Mi Amore Staff AKV', '2025-11-24 22:43:24', NULL, NULL, NULL, NULL, NULL, NULL),
(76, NULL, '241125-076', 70.00, 'cash', 'kiosk', '24112504', '12', 'Mi Amore Staff AKV', '2025-11-24 23:13:53', NULL, NULL, NULL, NULL, NULL, NULL),
(77, NULL, '241125-077', 70.00, 'cash', 'kiosk', '24112505', '12', 'Mi Amore Staff AKV', '2025-11-24 23:19:28', NULL, NULL, NULL, NULL, NULL, NULL),
(78, NULL, '241125-078', 70.00, 'cash', 'kiosk', '24112506', '12', 'Mi Amore Staff AKV', '2025-11-24 23:32:51', NULL, NULL, NULL, NULL, NULL, NULL),
(79, NULL, '241125-079', 70.00, 'cash', 'kiosk', '24112507', '12', 'Mi Amore Staff AKV', '2025-11-24 23:37:20', NULL, NULL, NULL, NULL, NULL, NULL),
(80, NULL, '241125-080', 90.00, 'cash', 'kiosk', '24112509', '12', 'Mi Amore Staff AKV', '2025-11-24 23:43:26', NULL, NULL, NULL, NULL, NULL, NULL),
(81, NULL, '241125-081', 70.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 00:43:55', NULL, NULL, NULL, NULL, NULL, NULL),
(82, NULL, '241125-082', 180.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 00:55:50', NULL, NULL, NULL, NULL, NULL, NULL),
(83, NULL, '241125-083', 140.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 01:28:00', NULL, NULL, NULL, NULL, NULL, NULL),
(84, NULL, '241125-084', 180.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 01:30:13', NULL, NULL, NULL, NULL, NULL, NULL),
(85, NULL, '241125-085', 370.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 01:45:44', NULL, NULL, NULL, NULL, NULL, NULL),
(86, NULL, '241125-086', 100.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 01:48:51', NULL, NULL, NULL, NULL, NULL, NULL),
(87, NULL, '241125-087', 120.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:31:56', NULL, NULL, NULL, NULL, NULL, NULL),
(88, NULL, '241125-088', 140.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:38:25', NULL, NULL, NULL, NULL, NULL, NULL),
(89, NULL, '241125-089', 270.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:40:03', NULL, NULL, NULL, NULL, NULL, NULL),
(90, NULL, '241125-090', 90.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:40:50', NULL, NULL, NULL, NULL, NULL, NULL),
(91, NULL, '241125-091', 140.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:42:00', NULL, NULL, NULL, NULL, NULL, NULL),
(92, NULL, '241125-092', 140.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:49:34', NULL, NULL, NULL, NULL, NULL, NULL),
(93, NULL, '241125-093', 130.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 02:51:44', NULL, NULL, NULL, NULL, NULL, NULL),
(94, NULL, '241125-094', 90.00, 'Cash', 'counter', '', '14', 'Mi Amore Staff CB', '2025-11-25 05:04:54', NULL, NULL, NULL, NULL, NULL, NULL),
(95, NULL, '241125-095', 120.00, 'Cash', 'counter', '', '14', 'Mi Amore Staff CB', '2025-11-25 05:15:39', NULL, NULL, NULL, NULL, NULL, NULL),
(96, NULL, '241125-096', 80.00, 'Cash', 'counter', '', '14', 'Mi Amore Staff CB', '2025-11-25 05:16:06', NULL, NULL, NULL, NULL, NULL, NULL),
(97, NULL, '241125-097', 100.00, 'Cash', 'counter', '', '14', 'Mi Amore Staff CB', '2025-11-25 05:50:14', NULL, NULL, NULL, NULL, NULL, NULL),
(98, NULL, '241125-098', 100.00, 'Cash', 'counter', '', '14', 'Mi Amore Staff CB', '2025-11-25 05:59:18', NULL, NULL, NULL, NULL, NULL, NULL),
(99, NULL, '241125-099', 100.00, 'Cash', 'counter', '', '14', 'Mi Amore Staff CB', '2025-11-25 06:02:22', NULL, NULL, NULL, NULL, NULL, NULL),
(100, 9, 'DEL-251125-01', 135.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-25 04:38:47', 'Delivered', 35.00, '', NULL, NULL, NULL),
(101, 9, 'DEL-251125-02', 95.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-25 04:43:25', 'Delivered', 25.00, '', NULL, NULL, NULL),
(102, 9, 'DEL-251125-03', 115.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-25 04:46:15', 'Delivered', 35.00, '', NULL, NULL, NULL),
(103, 9, 'DEL-251125-04', 115.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-25 04:52:28', 'Delivered', 35.00, '', NULL, NULL, NULL),
(104, 9, 'DEL-251125-05', 125.00, 'cash_on_delivery', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-25 04:55:53', 'Delivered', 35.00, '', 5, 'bughhs', '2025-11-25 13:04:24'),
(105, 8, 'DEL-211125-09', 155.00, 'gcash', 'delivery', NULL, '14', 'Mi Amore Staff CB', '2025-11-25 05:06:03', 'Delivered', 35.00, '', NULL, NULL, NULL),
(106, NULL, '251125-106', 140.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 20:07:35', NULL, NULL, NULL, NULL, NULL, NULL),
(107, NULL, '251125-107', 270.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 20:13:30', NULL, NULL, NULL, NULL, NULL, NULL),
(108, NULL, '251125-108', 940.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 20:14:44', NULL, NULL, NULL, NULL, NULL, NULL),
(109, NULL, '251125-109', 120.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 20:43:50', NULL, NULL, NULL, NULL, NULL, NULL),
(110, NULL, '251125-110', 420.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-25 20:52:38', NULL, NULL, NULL, NULL, NULL, NULL),
(111, 8, 'DEL-251125-06', 155.00, 'gcash', 'delivery', NULL, '12', 'Mi Amore Staff AKV', '2025-11-25 15:25:27', 'Delivered', 35.00, '', 5, 'wow', '2025-11-25 22:25:40'),
(112, NULL, '251125-112', 60.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-26 00:34:34', NULL, NULL, NULL, NULL, NULL, NULL),
(113, NULL, '251125-113', 260.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-26 00:36:29', NULL, NULL, NULL, NULL, NULL, NULL),
(114, NULL, '251125-114', 100.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-26 01:06:26', NULL, NULL, NULL, NULL, NULL, NULL),
(115, NULL, '251125-115', 70.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-26 01:32:51', NULL, NULL, NULL, NULL, NULL, NULL),
(116, NULL, '251125-116', 60.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-26 01:34:44', NULL, NULL, NULL, NULL, NULL, NULL),
(117, NULL, '251125-117', 80.00, 'Cash', 'counter', '', '12', 'Mi Amore Staff AKV', '2025-11-26 02:48:03', NULL, NULL, NULL, NULL, NULL, NULL),
(118, NULL, '251125-118', 120.00, 'cash', 'kiosk', '26112501', '12', 'Mi Amore Staff AKV', '2025-11-26 05:26:15', NULL, NULL, NULL, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `order_items`
--

CREATE TABLE `order_items` (
  `order_items_id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `item_id` int(11) DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `qty` int(11) NOT NULL,
  `size` varchar(32) DEFAULT NULL,
  `temp` varchar(32) DEFAULT NULL,
  `flavor` varchar(64) DEFAULT NULL,
  `addons` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`addons`)),
  `unit_price` decimal(10,2) NOT NULL,
  `total_price` decimal(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `order_items`
--

INSERT INTO `order_items` (`order_items_id`, `order_id`, `item_id`, `name`, `qty`, `size`, `temp`, `flavor`, `addons`, `unit_price`, `total_price`) VALUES
(1, 63, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[\"Extra Garlic Sauce\"]', 140.00, 140.00),
(2, 63, 49, 'Cheese Sticks', 1, '15', '', '', '[]', 80.00, 80.00),
(3, 63, 52, 'Twister Fries', 1, 'R', '', '', '[]', 100.00, 100.00),
(4, 63, 17, 'Mango Frutti', 2, 'R', '', '', '[\"Nata\"]', 100.00, 200.00),
(5, 64, 48, 'Specialty Matcha', 1, '0', 'Iced', NULL, '[\"Extra Espresso Shot\"]', 310.00, 310.00),
(6, 64, 10, 'Platter # 3', 1, '0', NULL, 'SOUR & CREAM', '[]', 210.00, 210.00),
(7, 65, 64, 'Mango Graham Croffle', 1, '0', NULL, NULL, '[]', 150.00, 150.00),
(8, 65, 17, 'Mango Frutti', 2, '0', NULL, NULL, '[]', 80.00, 160.00),
(9, 66, 54, 'Frenchfry', 5, '0', NULL, NULL, '[]', 130.00, 650.00),
(10, 67, 10, 'Platter # 3', 2, '0', NULL, 'PLAIN', '[]', 210.00, 420.00),
(11, 68, 11, 'Classic Lemonade', 1, '0', NULL, NULL, '[]', 60.00, 60.00),
(12, 69, 57, 'Mozza Ramyeon', 1, '0', NULL, NULL, '[]', 145.00, 145.00),
(13, 70, 3, 'Caramel Iced Coffee', 1, '0', NULL, NULL, '[\"Nata\"]', 100.00, 100.00),
(14, 70, 59, 'Croffle With Syrup', 1, '0', NULL, NULL, '[]', 110.00, 110.00),
(15, 70, 11, 'Classic Lemonade', 1, '0', NULL, NULL, '[]', 60.00, 60.00),
(16, 71, 48, 'Specialty Matcha', 1, '0', 'Hot', NULL, '[]', 250.00, 250.00),
(17, 71, 9, 'Platter # 2', 3, '0', NULL, 'BBQ', '[]', 160.00, 480.00),
(18, 71, 51, 'Chicken Nuggets', 1, '0', NULL, NULL, '[]', 135.00, 135.00),
(19, 72, 61, 'Oreo Croffle', 3, '0', NULL, NULL, '[]', 150.00, 450.00),
(20, 73, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(21, 74, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(22, 75, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(23, 76, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(24, 77, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(25, 78, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(26, 79, 70, 'Fries', 1, 'R', '', 'CHEESE', '[]', 70.00, 70.00),
(27, 80, 70, 'Fries', 1, 'L', '', 'BBQ', '[]', 90.00, 90.00),
(28, 81, 71, 'Hash Brown', 1, '2', '', '', '[]', 70.00, 70.00),
(29, 82, 71, 'Hash Brown', 1, '3', '', '', '[]', 100.00, 100.00),
(30, 82, 72, 'Cheese Sticks', 1, '15', '', '', '[]', 80.00, 80.00),
(31, 83, 70, 'Fries', 2, 'R', '', 'BBQ', '[]', 70.00, 140.00),
(32, 84, 70, 'Fries', 2, 'L', '', 'BBQ', '[]', 90.00, 180.00),
(33, 85, 70, 'Fries', 3, 'L', '', 'PLAIN', '[]', 90.00, 270.00),
(34, 85, 71, 'Hash Brown', 1, '3', '', '', '[]', 100.00, 100.00),
(35, 86, 71, 'Hash Brown', 1, '3', '', '', '[]', 100.00, 100.00),
(36, 87, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[]', 120.00, 120.00),
(37, 88, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[\"Extra Garlic Sauce\"]', 140.00, 140.00),
(38, 89, 51, 'Chicken Nuggets', 2, 'R', '', '', '[]', 135.00, 270.00),
(39, 90, 70, 'Fries', 1, 'L', '', 'BBQ', '[]', 90.00, 90.00),
(40, 91, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[\"Extra Garlic Sauce\"]', 140.00, 140.00),
(41, 92, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[\"Extra Garlic Sauce\"]', 140.00, 140.00),
(42, 93, 43, 'Beef Quesadillas', 1, 'R', '', '', '[]', 130.00, 130.00),
(43, 94, 1, 'Classic Iced Coffee', 1, 'R', '', '', '[\"Pearls\"]', 90.00, 90.00),
(44, 95, 4, 'Hazelnut Iced Coffee', 1, 'R', '', '', '[\"Extra coffee shot\"]', 120.00, 120.00),
(45, 96, 2, 'Vanilla Iced Coffee', 1, 'R', '', '', '[]', 80.00, 80.00),
(46, 97, 3, 'Caramel Iced Coffee', 1, 'R', '', '', '[\"Pearls\"]', 100.00, 100.00),
(47, 98, 4, 'Hazelnut Iced Coffee', 1, 'R', '', '', '[\"Pearls\"]', 100.00, 100.00),
(48, 99, 5, 'French Vanilla Iced Coffee', 1, 'R', '', '', '[\"Pearls\"]', 100.00, 100.00),
(49, 100, 58, 'Plain Croffle', 1, '0', NULL, NULL, '[]', 100.00, 100.00),
(50, 101, 1, 'Classic Iced Coffee', 1, '0', NULL, NULL, '[]', 70.00, 70.00),
(51, 102, 3, 'Caramel Iced Coffee', 1, '0', NULL, NULL, '[]', 80.00, 80.00),
(52, 103, 3, 'Caramel Iced Coffee', 1, '0', NULL, NULL, '[]', 80.00, 80.00),
(53, 104, 21, 'Classic Bubble', 1, '0', NULL, NULL, '[]', 90.00, 90.00),
(54, 105, 13, 'Charcoal Lemonade', 1, '0', NULL, NULL, '[\"Pearls\",\"Nata\"]', 120.00, 120.00),
(55, 106, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[\"Extra Garlic Sauce\"]', 140.00, 140.00),
(56, 107, 43, 'Beef Quesadillas', 1, 'R', '', '', '[\"extra_garlic_sauce\"]', 150.00, 150.00),
(57, 107, 42, 'Cheese Quesadillas', 1, 'R', '', '', '[]', 120.00, 120.00),
(58, 108, 56, 'Chessy', 5, 'R', '', '', '[]', 135.00, 675.00),
(59, 108, 55, 'Mozza', 1, 'R', '', '', '[]', 135.00, 135.00),
(60, 108, 54, 'Frenchfry', 1, 'R', '', '', '[]', 130.00, 130.00),
(61, 109, 8, 'Platter # 1', 1, 'R', '', 'BBQ', '[]', 120.00, 120.00),
(62, 110, 10, 'Platter # 3', 2, 'R', '', 'PLAIN', '[]', 210.00, 420.00),
(63, 111, 42, 'Cheese Quesadillas', 1, '0', NULL, NULL, '[]', 120.00, 120.00),
(64, 112, 7, 'Brewed Coffee', 1, 'R', 'Iced', '', '[]', 60.00, 60.00),
(65, 113, 69, 'Strawberry Croffle', 1, 'R', '', '', '[]', 150.00, 150.00),
(66, 113, 59, 'Croffle With Syrup', 1, 'R', '', '', '[]', 110.00, 110.00),
(67, 114, 7, 'Brewed Coffee', 1, 'R', 'Hot', '', '[\"extra_matcha\"]', 100.00, 100.00),
(68, 115, 11, 'Classic Lemonade', 1, 'L', '', '', '[]', 70.00, 70.00),
(69, 116, 11, 'Classic Lemonade', 1, 'R', '', '', '[]', 60.00, 60.00),
(70, 117, 16, 'Citro Frutti', 1, 'R', '', '', '[]', 80.00, 80.00),
(71, 118, 38, 'Pure Matcha Latte', 1, 'R', 'Hot', '', '[]', 120.00, 120.00);

-- --------------------------------------------------------

--
-- Table structure for table `stocks`
--

CREATE TABLE `stocks` (
  `id` int(11) NOT NULL,
  `ingredient_name` varchar(191) DEFAULT NULL,
  `category` varchar(191) DEFAULT NULL,
  `batch_number` varchar(191) DEFAULT NULL,
  `quantity_purchased` varchar(100) DEFAULT NULL,
  `quantity_pieces` varchar(100) DEFAULT NULL,
  `unit` varchar(50) DEFAULT NULL,
  `price_per_unit` decimal(12,2) DEFAULT NULL,
  `total_cost` decimal(12,2) DEFAULT NULL,
  `date_received` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `is_out` tinyint(1) DEFAULT 0,
  `out_date` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `stocks`
--

INSERT INTO `stocks` (`id`, `ingredient_name`, `category`, `batch_number`, `quantity_purchased`, `quantity_pieces`, `unit`, `price_per_unit`, `total_cost`, `date_received`, `expiry_date`, `status`, `is_out`, `out_date`, `created_at`) VALUES
(3, 'Fries', NULL, '1', '5 packs', '5000', 'g', 120.00, 600.00, '2025-11-24', '2025-12-25', 'Good', 0, NULL, '2025-11-24 19:56:09'),
(4, 'Cheese Powder', NULL, '1', '10 packs', '100', 'g', 50.00, 500.00, '2025-11-24', '2026-02-25', 'Good', 0, NULL, '2025-11-24 19:57:14'),
(5, 'BBQ Powder', NULL, '1', '1', '500', 'g', 150.00, 150.00, '2025-11-24', '2025-12-01', 'Near Expiry', 0, NULL, '2025-11-24 23:42:25'),
(7, 'Nuggets', NULL, '1', '5 packs', '60', 'pcs', 155.00, 775.00, '2025-11-24', '2025-12-07', 'Good', 0, NULL, '2025-11-25 02:22:28'),
(8, 'Cheese', NULL, '1', '5 box', '800', 'g', 202.00, 1010.00, '2025-11-24', '2026-03-24', 'Good', 0, NULL, '2025-11-25 02:25:06'),
(9, 'Pita Bread', NULL, '1', '5 plactics', '50', 'pcs', 300.00, 1500.00, '2025-11-24', '2026-01-25', 'Good', 0, NULL, '2025-11-25 02:26:08'),
(10, 'Garlic Sauce', NULL, '1', '1 bottle', '1000', 'g', 750.00, 750.00, '2025-11-24', '2026-02-17', 'Good', 0, NULL, '2025-11-25 02:26:55'),
(11, 'Ground Beef', NULL, '1', '3 packs', '150', 'g', 300.00, 900.00, '2025-11-24', '2025-12-01', 'Near Expiry', 0, NULL, '2025-11-25 02:51:08'),
(12, 'Mozza', NULL, '1', '3 packs', '15', 'pcs', 500.00, 1500.00, '2025-11-24', '2025-12-18', 'Good', 0, NULL, '2025-11-25 02:54:33'),
(13, 'FrenchFry', NULL, '1', '3 packs', '15', 'pcs', 500.00, 1500.00, '2025-11-24', '2025-12-17', 'Good', 0, NULL, '2025-11-25 02:57:11'),
(14, 'Cheesy', 'KOREAN CORNDOGS', '1', '10', '200', 'pcs', 200.00, 2000.00, '2025-11-24', '2025-12-25', 'Good', 0, NULL, '2025-11-25 03:25:57'),
(17, 'Cheese Sticks', 'PLATTERS', '1', '5 packs', '100', 'pcs', 130.00, 650.00, '2025-11-24', '2025-12-01', 'Near Expiry', 0, NULL, '2025-11-25 03:38:30'),
(18, 'Nuggets', 'PLATTERS', '2', '3 packs', '60', 'pcs', 140.00, 420.00, NULL, '2025-11-30', 'Near Expiry', 0, NULL, '2025-11-25 03:39:08'),
(19, 'Coffee', NULL, '1', '2', '2000', 'g', 450.00, 900.00, '2025-11-24', '2025-12-31', 'Good', 0, NULL, '2025-11-25 04:06:43'),
(20, 'Sugar', NULL, '1', '3 packs', '3000', 'g', 150.00, 450.00, '2025-11-24', '2025-12-28', 'Good', 0, NULL, '2025-11-25 04:07:35'),
(21, 'Vanilla', NULL, '1', '3 Bottles', '1500', 'ml', 250.00, 750.00, '2025-11-24', '2026-02-24', 'Good', 0, NULL, '2025-11-25 05:09:47'),
(22, 'Caramel', NULL, '1', '2 Bottles', '500', 'ml', 150.00, 300.00, '2025-11-24', '2026-01-03', 'Good', 0, NULL, '2025-11-25 05:12:09'),
(23, 'Hazelnut', NULL, '1', '3 Bottles', '2250', 'ml', 750.00, 2250.00, '2025-11-24', '2026-02-22', 'Good', 0, NULL, '2025-11-25 05:15:21'),
(24, 'French Vanilla', NULL, '1', '2 Bottles', '1500', 'ml', 300.00, 600.00, '2025-11-24', '2026-01-25', 'Good', 0, NULL, '2025-11-25 05:20:09'),
(25, 'Condensed', NULL, '1', '3 cans', '1140', 'g', 90.00, 270.00, '2025-11-24', '2026-02-03', 'Good', 0, NULL, '2025-11-25 05:31:04'),
(26, 'Full Cream', NULL, '1', '4 box', '1000', 'ml', 180.00, 720.00, '2025-11-24', '2025-12-31', 'Good', 0, NULL, '2025-11-25 05:32:32'),
(28, 'Pearls', NULL, '1', '2 packs', '500', 'g', 180.00, 360.00, '2025-11-24', '2025-12-09', 'Good', 0, NULL, '2025-11-25 05:55:02'),
(29, 'Cheese Powder', NULL, '2', '3 packs', '45', 'g', 55.00, 165.00, NULL, '2026-03-03', 'Good', 0, NULL, '2025-11-25 20:28:02'),
(30, 'Honey Butter', NULL, '1', '3 packs', '45', 'pcs', 55.00, 165.00, '2025-11-25', '2026-03-03', 'Good', 0, NULL, '2025-11-25 20:28:40'),
(31, 'Sour & Cream Powder', NULL, '1', '3 packs', '45', 'pcs', 55.00, 165.00, '2025-11-25', '2026-03-03', 'Good', 0, NULL, '2025-11-25 20:39:39'),
(34, 'Mojos', NULL, '1', '1 plastic', '50', 'g', 150.00, 150.00, '2025-11-25', '2026-06-05', 'Good', 0, NULL, '2025-11-25 21:46:28'),
(35, 'Twister Fries', NULL, '1', '1 plastic', '50', 'pcs', 150.00, 150.00, '2025-11-25', '2026-06-05', 'Good', 0, NULL, '2025-11-25 21:48:28'),
(36, 'Hash Brown', NULL, '1', '3 packs', '30', 'pcs', 95.00, 285.00, '2025-11-25', '2026-02-07', 'Good', 0, NULL, '2025-11-25 21:49:12'),
(37, 'Croffles', NULL, '1', '5 plastic', '50', 'pcs', 450.00, 2250.00, '2025-11-25', '2025-11-27', 'Near Expiry', 0, NULL, '2025-11-25 22:46:11'),
(38, 'Frosty Whip', NULL, '1', '5 packs', '250', 'g', 250.00, 1250.00, '2025-11-25', '2026-03-16', 'Good', 0, NULL, '2025-11-25 22:46:56'),
(39, 'Syrup', NULL, '1', '3 bottles', '150', 'ml', 250.00, 750.00, '2025-11-25', '2026-04-26', 'Good', 0, NULL, '2025-11-25 22:51:12'),
(40, 'Strawberry Jam', NULL, '1', '1 bottle', '50', 'ml', 650.00, 650.00, '2025-11-25', '2026-04-28', 'Good', 0, NULL, '2025-11-25 22:52:45'),
(41, 'Large Cup', NULL, '1', '5 bundled', '500', 'pcs', 200.00, 1000.00, '2025-11-25', NULL, 'Good', 0, NULL, '2025-11-25 23:42:44'),
(42, 'Regular Cup', NULL, '1', '3 bundles', '300', 'pcs', 200.00, 1000.00, '2025-11-25', NULL, 'Good', 0, NULL, '2025-11-25 23:44:00'),
(43, 'Nata', NULL, '1', '1 pack', '500', 'g', 200.00, 200.00, '2025-11-25', '2026-01-21', 'Good', 0, NULL, '2025-11-26 00:39:02'),
(44, 'Coffee Cup', NULL, '1', '3 bundles', '150', 'pcs', 300.00, 900.00, '2025-11-25', NULL, 'Good', 0, NULL, '2025-11-26 01:00:19'),
(45, 'Matcha', NULL, '1', '3', '750', 'g', 750.00, 2250.00, '2025-11-25', '2026-07-12', 'Good', 0, NULL, '2025-11-26 01:04:41'),
(46, 'Fructose', NULL, '1', '2 gallon', '50000', 'ml', 1500.00, 3000.00, '2025-11-25', '2026-09-16', 'Good', 0, NULL, '2025-11-26 01:29:04'),
(47, 'Lemon', NULL, '1', '3 packs', '30', 'pcs', 300.00, 900.00, '2025-11-25', '2026-01-01', 'Good', 0, NULL, '2025-11-26 01:29:58'),
(48, 'Water', NULL, '1', '2 gallon', '2000', 'ml', 50.00, 100.00, '2025-11-25', NULL, 'Good', 0, NULL, '2025-11-26 01:32:02'),
(49, 'Orange Syrup', NULL, '1', '1 bottle', '1000', 'ml', 350.00, 350.00, '2025-11-25', '2026-01-07', 'Good', 0, NULL, '2025-11-26 02:47:17'),
(50, 'Watermelon', NULL, '1', '2 pcs', '2', 'pcs', 100.00, 200.00, '2025-11-25', '2025-12-03', 'Good', 0, NULL, '2025-11-26 02:49:37'),
(51, 'Strawberry Popping Bobba', NULL, '1', '2 packs', '500', 'g', 400.00, 800.00, '2025-11-25', '2025-12-18', 'Good', 0, NULL, '2025-11-26 02:50:22'),
(52, 'Creamer', NULL, '1', '5 packs', '2500', 'g', 670.00, 3350.00, '2025-11-25', '2026-11-24', 'Good', 0, NULL, '2025-11-26 04:46:19'),
(53, 'Blueberry Jam', NULL, '1', '1 bottle', '50', 'ml', 590.00, 590.00, '2025-11-25', '2026-07-14', 'Good', 0, NULL, '2025-11-26 04:48:12'),
(54, 'Black Tea', NULL, '1', '5 bags', '3750', 'ml', 670.00, 3350.00, '2025-11-25', '2026-06-22', 'Good', 0, NULL, '2025-11-26 04:50:33'),
(55, 'Milk', NULL, '1', '3 box', '3000', 'ml', 579.00, 1737.00, '2025-11-25', '2025-12-10', 'Good', 0, NULL, '2025-11-26 05:23:58');

-- --------------------------------------------------------

--
-- Table structure for table `stocks_ordered`
--

CREATE TABLE `stocks_ordered` (
  `id` int(11) NOT NULL,
  `ingredient_name` varchar(191) DEFAULT NULL,
  `batch_number` varchar(191) DEFAULT NULL,
  `quantity_pieces` varchar(100) DEFAULT NULL,
  `unit` varchar(50) DEFAULT NULL,
  `total_cost` decimal(12,2) DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `stocks_ordered`
--

INSERT INTO `stocks_ordered` (`id`, `ingredient_name`, `batch_number`, `quantity_pieces`, `unit`, `total_cost`, `expiry_date`, `status`, `created_at`) VALUES
(3, 'Fries', '1', '3650', 'g', 600.00, '2025-12-25', 'Received', '2025-11-24 19:56:09'),
(4, 'Cheese Powder', '1', '0', 'g', 500.00, '2026-02-25', 'Consumed', '2025-11-24 19:57:14'),
(5, 'BBQ Powder', '1', '0', 'g', 150.00, '2025-12-01', 'Consumed', '2025-11-24 23:42:25'),
(6, 'Hash Brown', '1', '0', 'pcs', 310.00, '2025-12-25', 'Consumed', '2025-11-25 00:42:40'),
(7, 'Nuggets', '1', '44', 'pcs', 775.00, '2025-12-07', 'Received', '2025-11-25 02:22:28'),
(8, 'Cheese', '1', '500', 'g', 1010.00, '2026-03-24', 'Received', '2025-11-25 02:25:06'),
(9, 'Pita Bread', '1', '34', 'pcs', 1500.00, '2026-01-25', 'Received', '2025-11-25 02:26:08'),
(10, 'Garlic Sauce', '1', '980', 'g', 750.00, '2026-02-17', 'Received', '2025-11-25 02:26:55'),
(11, 'Ground Beef', '1', '90', 'g', 900.00, '2025-12-01', 'Received', '2025-11-25 02:51:08'),
(12, 'Mozza', '1', '14', 'pcs', 1500.00, '2025-12-18', 'Received', '2025-11-25 02:54:33'),
(13, 'FrenchFry', '1', '14', 'pcs', 1500.00, '2025-12-17', 'Received', '2025-11-25 02:57:11'),
(14, 'Cheesy', '1', '195', 'pcs', 2000.00, '2025-12-25', 'Received', '2025-11-25 03:25:57'),
(17, 'Cheese Sticks', '1', '75', 'pcs', 650.00, '2025-12-01', 'Received', '2025-11-25 03:38:30'),
(18, 'Nuggets', '2', '60', 'pcs', 420.00, '2025-11-30', 'Near Expiry', '2025-11-25 03:39:08'),
(19, 'Coffee', '1', '1885', 'g', 900.00, '2025-12-31', 'Received', '2025-11-25 04:06:43'),
(20, 'Sugar', '1', '2950', 'g', 450.00, '2025-12-28', 'Received', '2025-11-25 04:07:35'),
(21, 'Vanilla', '1', '1485', 'ml', 750.00, '2026-02-24', 'Received', '2025-11-25 05:09:47'),
(22, 'Caramel', '1', '485', 'ml', 300.00, '2026-01-03', 'Received', '2025-11-25 05:12:09'),
(23, 'Hazelnut', '1', '2210', 'ml', 2250.00, '2026-02-22', 'Received', '2025-11-25 05:15:21'),
(24, 'French Vanilla', '1', '1480', 'ml', 600.00, '2026-01-25', 'Received', '2025-11-25 05:20:09'),
(25, 'Condensed', '1', '1140', 'g', 270.00, '2026-02-03', 'Received', '2025-11-25 05:31:04'),
(26, 'Full Cream', '1', '1000', 'ml', 720.00, '2025-12-31', 'Received', '2025-11-25 05:32:32'),
(28, 'Pearls', '1', '495', 'g', 360.00, '2025-12-09', 'Received', '2025-11-25 05:55:02'),
(29, 'Cheese Powder', '2', '45', 'g', 165.00, '2026-03-03', 'Good', '2025-11-25 20:28:02'),
(30, 'Honey Butter', '1', '45', 'pcs', 165.00, '2026-03-03', 'Received', '2025-11-25 20:28:40'),
(31, 'Sour & Cream Powder', '1', '39', 'pcs', 165.00, '2026-03-03', 'Received', '2025-11-25 20:39:39'),
(34, 'Mojos', '1', '50', 'g', 150.00, '2026-06-05', 'Received', '2025-11-25 21:46:28'),
(35, 'Twister Fries', '1', '50', 'pcs', 150.00, '2026-06-05', 'Received', '2025-11-25 21:48:28'),
(36, 'Hash Brown', '1', '30', 'pcs', 285.00, '2026-02-07', 'Received', '2025-11-25 21:49:12'),
(37, 'Croffles', '1', '47', 'pcs', 2250.00, '2025-11-27', 'Received', '2025-11-25 22:46:11'),
(38, 'Frosty Whip', '1', '240', 'g', 1250.00, '2026-03-16', 'Received', '2025-11-25 22:46:56'),
(39, 'Syrup', '1', '140', 'ml', 750.00, '2026-04-26', 'Received', '2025-11-25 22:51:12'),
(40, 'Strawberry Jam', '1', '40', 'ml', 650.00, '2026-04-28', 'Received', '2025-11-25 22:52:45'),
(41, 'Large Cup', '1', '499', 'pcs', 1000.00, NULL, 'Received', '2025-11-25 23:42:44'),
(42, 'Regular Cup', '1', '297', 'pcs', 1000.00, NULL, 'Received', '2025-11-25 23:44:00'),
(43, 'Nata', '1', '500', 'g', 200.00, '2026-01-21', 'Received', '2025-11-26 00:39:02'),
(44, 'Coffee Cup', '1', '148', 'pcs', 900.00, NULL, 'Received', '2025-11-26 01:00:19'),
(45, 'Matcha', '1', '722', 'g', 2250.00, '2026-07-12', 'Received', '2025-11-26 01:04:41'),
(46, 'Fructose', '1', '49930', 'ml', 3000.00, '2026-09-16', 'Received', '2025-11-26 01:29:04'),
(47, 'Lemon', '1', '29.25', 'pcs', 900.00, '2026-01-01', 'Received', '2025-11-26 01:29:58'),
(48, 'Water', '1', '1390', 'ml', 100.00, NULL, 'Received', '2025-11-26 01:32:02'),
(49, 'Orange Syrup', '1', '975', 'ml', 350.00, '2026-01-07', 'Received', '2025-11-26 02:47:17'),
(50, 'Watermelon', '1', '2', 'pcs', 200.00, '2025-12-03', 'Received', '2025-11-26 02:49:37'),
(51, 'Strawberry Popping Bobba', '1', '500', 'g', 800.00, '2025-12-18', 'Received', '2025-11-26 02:50:22'),
(52, 'Creamer', '1', '2500', 'g', 3350.00, '2026-11-24', 'Received', '2025-11-26 04:46:19'),
(53, 'Blueberry Jam', '1', '50', 'ml', 590.00, '2026-07-14', 'Received', '2025-11-26 04:48:12'),
(54, 'Black Tea', '1', '3750', 'ml', 3350.00, '2026-06-22', 'Received', '2025-11-26 04:50:33'),
(55, 'Milk', '1', '2880', 'ml', 1737.00, '2025-12-10', 'Received', '2025-11-26 05:23:58');

-- --------------------------------------------------------

--
-- Table structure for table `table_reservations`
--

CREATE TABLE `table_reservations` (
  `id` int(11) NOT NULL,
  `table_id` int(11) NOT NULL,
  `customer_name` varchar(100) NOT NULL,
  `customer_contact` varchar(20) DEFAULT NULL,
  `reservation_date` date NOT NULL,
  `reservation_time` time NOT NULL,
  `number_of_guests` int(11) NOT NULL,
  `status` enum('pending','confirmed','cancelled','completed') DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `staff_name` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `staff_id` varchar(50) DEFAULT NULL,
  `role` enum('OWNER','STAFF') NOT NULL,
  `name` varchar(100) NOT NULL,
  `image` varchar(250) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `date_added` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `staff_id`, `role`, `name`, `image`, `email`, `username`, `password`, `date_added`) VALUES
(1, NULL, 'OWNER', 'MIAMORE', NULL, NULL, 'MIAMORE', '$2y$10$u40Nff3b8qLz1aXlPMfUfe4PUsLCU9No6XZHUi6xlbWvkARVwQPTK', '2025-11-08 23:38:06'),
(11, 'STF006', 'STAFF', 'Ryan Joseph Acbang', 'staff/STF006_1763710636.jpg', 'ryanjosephacbang69@gmail.com', 'Mi Amore Staff RJA', '$2y$10$NavpJ66riAWO8D3S2zdTk.uEqhH2/La9Y/dCUdyVJrGo8XvAhqR6.', '2025-11-21 15:37:16'),
(12, 'STF007', 'STAFF', 'Ariane Kaye Vecinal', 'staff/STF007_1763710656.jpg', 'arianekayevecinal20@gmail.com', 'Mi Amore Staff AKV', '$2y$10$5HxX1zDCl52LySQlD/2KC.gRs.iVZlGOk..BeTY1wPmctIxegnqXu', '2025-11-21 15:37:36'),
(13, 'STF008', 'STAFF', 'Noreen Grace Gonzales', 'staff/STF008_1763710705.jpg', 'noreengonzales86@gmail.com', 'Mi Amore Staff NGG', '$2y$10$YNiHhXcmyCKJjmdUpq12dO2gk4BGq/PKQfwZMIn1buyj3Zcxh86.2', '2025-11-21 15:38:25'),
(14, 'STF009', 'STAFF', 'Chedric Bascoguin', 'staff/STF009_1763710765.jpg', 'chedricbascoguin27@gmail.com', 'Mi Amore Staff CB', '$2y$10$UkznMjuygN.JhKH/Alnx.OS9Q8/S.7nerf1LJt4t9S7pNV9flS3te', '2025-11-21 15:39:25'),
(15, 'STF010', 'STAFF', 'Christian Anchorez', 'staff/STF010_1763710871.png', 'tian@gmail.com', 'Mi Amore Staff CA', '$2y$10$CqzBqtTDj/Ej4VWjkKY9bujjByVtReBlI0zSfvLndcBnDQbZOyhwS', '2025-11-21 15:41:11');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `cafe_tables`
--
ALTER TABLE `cafe_tables`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `table_number` (`table_number`);

--
-- Indexes for table `category`
--
ALTER TABLE `category`
  ADD PRIMARY KEY (`CategoryID`);

--
-- Indexes for table `customerregistration`
--
ALTER TABLE `customerregistration`
  ADD PRIMARY KEY (`CustomerRegistrationID`),
  ADD UNIQUE KEY `Email` (`Email`);

--
-- Indexes for table `ingredients`
--
ALTER TABLE `ingredients`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`);

--
-- Indexes for table `menuitem`
--
ALTER TABLE `menuitem`
  ADD PRIMARY KEY (`ItemID`),
  ADD KEY `CategoryID` (`CategoryID`);

--
-- Indexes for table `menuitemingredients`
--
ALTER TABLE `menuitemingredients`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `orders`
--
ALTER TABLE `orders`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_number` (`order_number`),
  ADD KEY `fk_customer_order` (`CustomerRegistrationID`);

--
-- Indexes for table `order_items`
--
ALTER TABLE `order_items`
  ADD PRIMARY KEY (`order_items_id`),
  ADD KEY `order_id` (`order_id`);

--
-- Indexes for table `stocks`
--
ALTER TABLE `stocks`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `stocks_ordered`
--
ALTER TABLE `stocks_ordered`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `table_reservations`
--
ALTER TABLE `table_reservations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `table_id` (`table_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `Username` (`username`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `cafe_tables`
--
ALTER TABLE `cafe_tables`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `category`
--
ALTER TABLE `category`
  MODIFY `CategoryID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=23;

--
-- AUTO_INCREMENT for table `customerregistration`
--
ALTER TABLE `customerregistration`
  MODIFY `CustomerRegistrationID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `ingredients`
--
ALTER TABLE `ingredients`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=90;

--
-- AUTO_INCREMENT for table `menuitem`
--
ALTER TABLE `menuitem`
  MODIFY `ItemID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=74;

--
-- AUTO_INCREMENT for table `menuitemingredients`
--
ALTER TABLE `menuitemingredients`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=808;

--
-- AUTO_INCREMENT for table `orders`
--
ALTER TABLE `orders`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=119;

--
-- AUTO_INCREMENT for table `order_items`
--
ALTER TABLE `order_items`
  MODIFY `order_items_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=72;

--
-- AUTO_INCREMENT for table `stocks`
--
ALTER TABLE `stocks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=56;

--
-- AUTO_INCREMENT for table `stocks_ordered`
--
ALTER TABLE `stocks_ordered`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=56;

--
-- AUTO_INCREMENT for table `table_reservations`
--
ALTER TABLE `table_reservations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `menuitem`
--
ALTER TABLE `menuitem`
  ADD CONSTRAINT `menuitem_ibfk_1` FOREIGN KEY (`CategoryID`) REFERENCES `category` (`CategoryID`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `orders`
--
ALTER TABLE `orders`
  ADD CONSTRAINT `fk_customer_order` FOREIGN KEY (`CustomerRegistrationID`) REFERENCES `customerregistration` (`CustomerRegistrationID`) ON DELETE SET NULL;

--
-- Constraints for table `order_items`
--
ALTER TABLE `order_items`
  ADD CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `table_reservations`
--
ALTER TABLE `table_reservations`
  ADD CONSTRAINT `table_reservations_ibfk_1` FOREIGN KEY (`table_id`) REFERENCES `cafe_tables` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
