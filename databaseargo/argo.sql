-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 28, 2026 at 09:20 PM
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
-- Database: `argo`
--

-- --------------------------------------------------------

--
-- Table structure for table `activities`
--

CREATE TABLE `activities` (
  `id` int(11) NOT NULL,
  `subject_id` int(11) NOT NULL,
  `term` enum('midterm','finals') NOT NULL,
  `category` enum('quiz','activity','exam') NOT NULL,
  `max_score` decimal(6,2) NOT NULL DEFAULT 100.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_group` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `activity_scores`
--

CREATE TABLE `activity_scores` (
  `activity_id` int(11) NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `score` decimal(6,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `authentication_codes`
--

CREATE TABLE `authentication_codes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `code_hash` varchar(255) NOT NULL,
  `purpose` enum('registration','login','reactivation','password_reset') NOT NULL,
  `expires_at` datetime NOT NULL,
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `authentication_codes`
--

INSERT INTO `authentication_codes` (`id`, `user_id`, `code_hash`, `purpose`, `expires_at`, `attempts`, `used_at`, `created_at`) VALUES
(32, 15, '$2y$10$XBB827YtcAspsWVNZXACpOYFaUZIcBr0AX8ZJ83Lj0oAJ0ZPuyvPa', 'login', '2026-10-19 15:42:01', 0, '2026-10-19 21:33:03', '2026-10-19 21:32:01'),
(45, 16, '$2y$10$G21FSgF67OSiA/zidSx0h.0rEgZ/SQMNJcDeteN5ePWUr6aeP/auy', 'login', '2026-10-19 16:45:56', 0, '2026-10-19 22:36:06', '2026-10-19 22:35:56'),
(46, 16, '$2y$10$8l8DNxbIlIBsDt939AR/d.6kZ3MUoniShVccATDSP2Q6IzOoZRgTC', 'login', '2026-10-19 18:24:01', 0, '2026-10-20 00:14:10', '2026-10-20 00:14:01'),
(47, 16, '$2y$10$7.M6V5HJOmffUhv6zgeDuOuZWic2I/.Nusxljsl.FUi7FWmRv.IO2', 'login', '2026-10-19 18:30:38', 0, '2026-10-20 00:20:46', '2026-10-20 00:20:38'),
(48, 16, '$2y$10$PQYlQ5UVoalsOAUvw/jSr.ehgiPQ4KJTsvn7IYrmA.cY2DN3Le3jG', 'login', '2026-10-19 18:46:01', 0, '2026-10-20 00:36:11', '2026-10-20 00:36:01'),
(49, 16, '$2y$10$ctONc5jkqkdW7oncf4fwaeFmkcYFZF3nC81GzRRUL5D7mbGlednb.', 'login', '2026-10-19 18:50:59', 0, '2026-10-20 00:41:08', '2026-10-20 00:40:59'),
(50, 16, '$2y$10$HShYx.eRcHAHdjoSH6hvzOCIPizeFDyVtTxdxnUptnWzyV4Boheoe', 'login', '2026-10-19 18:55:21', 0, '2026-10-20 00:45:29', '2026-10-20 00:45:21'),
(51, 16, '$2y$10$4lJwe1GUGaTmrj3FoYFRwOKkTcTEtKQO4zUXK6tYngSKWvXgpowv.', 'login', '2026-10-19 19:04:00', 0, '2026-10-20 00:54:07', '2026-10-20 00:54:00'),
(52, 16, '$2y$10$nMSyeiYWXR1p/ZJtHzQnTOA24EIO6eBw.e4y8Ra1QTsgNNxCR6yIC', 'login', '2026-10-19 19:08:14', 0, '2026-10-20 00:58:21', '2026-10-20 00:58:14'),
(53, 16, '$2y$10$V4ThOl3guCvxHAjOAADBwOrI.CjvbcpKxADKJOfcvo43O6uKxntJC', 'login', '2026-10-20 12:29:08', 0, '2026-10-20 18:19:19', '2026-10-20 18:19:08'),
(54, 16, '$2y$10$L3mdPcn.fBxFv3N8VR3xWOpaLDaALGq2Ks3RmZisD47WV4T97znNu', 'login', '2026-10-20 13:18:27', 0, '2026-10-20 19:08:29', '2026-10-20 19:08:27'),
(55, 16, '$2y$10$/i0j7/Ad0rzFpDnzMxEYqejf7swpzbry71rIQQQb7XKWgKxs7NAZS', 'login', '2026-10-20 13:18:29', 0, '2026-10-20 19:08:41', '2026-10-20 19:08:29'),
(56, 16, '$2y$10$chNu3.u.FrWUcbqJvfZdg.2zyuKB/SwtNk019uLVtbGSOz.07p4Re', 'login', '2026-11-19 10:04:52', 0, '2026-11-19 17:33:14', '2026-11-19 16:54:52'),
(57, 16, '$2y$10$vjqhaPFWg/KXvscLEZ7KZ.H48KrPdx0mSDOmQVmd8UD/NbH64BC4y', 'login', '2026-11-19 10:43:14', 0, '2026-11-19 17:33:24', '2026-11-19 17:33:14'),
(58, 16, '$2y$10$brS7Wp38f6aoZMz4.0A1YeFpdTsavGa9/tAldLtJ7MbA09Z3wbQSq', 'login', '2026-11-19 10:43:50', 0, '2026-11-19 17:34:02', '2026-11-19 17:33:50'),
(59, 16, '$2y$10$.K2yakxS9aLQNAPdSIm/neoYFctZU6iEmnNrh1xmT8K64Ct18nLaO', 'login', '2026-11-22 11:06:56', 0, '2026-11-22 17:56:58', '2026-11-22 17:56:56'),
(60, 16, '$2y$10$Bre.o5S.ek3izaLgMFZQduzEl98hlycAYu7OkQkyOLf9NxdkVKFpW', 'login', '2026-11-22 11:06:58', 0, '2026-11-22 17:57:07', '2026-11-22 17:56:58'),
(61, 16, '$2y$10$9bmRl9jf2Za6WVK1eeFhJ.JViK3a.f5Dryg1gVfIJvKUSUwm8K.26', 'login', '2026-11-22 11:07:21', 0, '2026-11-22 17:58:05', '2026-11-22 17:57:21'),
(62, 16, '$2y$10$NK7LXHojPNUL89ZWhbmNZuLjcBrroP56RygSYcN1u1Ppovq6E2aOK', 'login', '2026-11-22 11:08:47', 0, '2026-11-22 17:59:07', '2026-11-22 17:58:48'),
(63, 16, '$2y$10$ZCf8c1Ys20a02lYccabui.fR1D3ETmvftVUhYHgBN1uqWsCSSv096', 'login', '2026-11-23 01:17:35', 0, '2026-11-23 08:07:43', '2026-11-23 08:07:35'),
(64, 16, '$2y$10$5irQmjS1ItrgUUJhuJ.gxuy0GSE3E4322fBZ090a.l0QcQKpB5jCy', 'login', '2026-11-23 01:30:34', 0, '2026-11-23 08:20:44', '2026-11-23 08:20:34'),
(65, 16, '$2y$10$xxGIrwQ6qtJPPtOAJDGUN.YOTy6irQqMhHE6N/qIM1bWRsRRS2Xi.', 'login', '2026-11-23 01:34:38', 0, '2026-11-23 08:24:47', '2026-11-23 08:24:38'),
(66, 16, '$2y$10$aSsN6t6CBMwoINGryddc4.3rQbhYOrlIkjBKF8UKncjKD3L6c9v2G', 'login', '2026-11-23 01:47:12', 0, '2026-11-23 08:37:22', '2026-11-23 08:37:12'),
(67, 16, '$2y$10$tHleJommk.ncDC0.tH2e9.LRBEmMfWiRoTgKBUS3U87Iutd86694S', 'login', '2026-11-23 01:48:20', 0, '2026-11-23 08:38:29', '2026-11-23 08:38:20'),
(68, 16, '$2y$10$lTcj/F3xWgdL7926WtxaNeZ11XdBGsOgFtb2B9FbQh7pSHJN6jc72', 'login', '2026-11-23 01:48:58', 0, '2026-11-23 08:39:06', '2026-11-23 08:38:58'),
(69, 16, '$2y$10$bfslNXDXBdsX2Prcluytiu8czXCiDKggY3M0H/LgRrI3fEanph40O', 'login', '2026-11-23 01:57:45', 0, '2026-11-23 08:47:54', '2026-11-23 08:47:45'),
(70, 16, '$2y$10$bbe6yDegP1m4vBCxDHwWaOebowZMbzTjXICYrsa.QKMVeGj6XMKWW', 'login', '2026-11-24 18:39:33', 0, '2026-11-25 01:29:40', '2026-11-25 01:29:33'),
(71, 16, '$2y$10$PL.1kxZxJqfPfa7GHySPve6T6yoyI/hhcEZSDU9P0JllIKduvgXxm', 'password_reset', '2026-11-24 18:40:24', 0, '2026-11-25 01:30:32', '2026-11-25 01:30:24'),
(72, 16, '$2y$10$AeQl9n7Sc1PuP.zyxIdEwuxXbx8xUQyLTlszWRTCJK79ZiwZY2YxG', 'login', '2026-11-24 18:44:50', 0, '2026-11-25 01:34:57', '2026-11-25 01:34:50'),
(73, 16, '$2y$10$W34xkZsZXuNf/KpVmaOAQuyZDvihakIUeOf/q7IOH7Ldleq1CSC1O', 'login', '2026-11-26 19:08:41', 0, '2026-11-27 01:58:43', '2026-11-27 01:58:41'),
(74, 16, '$2y$10$sMOPaQJib2qIMVkoFqgdYONG0nyX.H4Wta29GnExTVOC9XDtJGnS6', 'login', '2026-11-26 19:08:43', 0, '2026-11-27 01:58:54', '2026-11-27 01:58:43'),
(75, 16, '$2y$10$WAiHap8eefG5bSgb.6iexuQ1uExVw4O5.E8fMGzFKBMo.FebySnGC', 'login', '2026-11-27 00:36:46', 0, '2026-11-27 07:26:48', '2026-11-27 07:26:46'),
(76, 16, '$2y$10$4HLbZ9Y0CRmJWXdwUPlxTeRQMNCS3iJS54B5v8SnD4LsZ6g9izjbS', 'login', '2026-11-27 00:36:48', 0, '2026-11-27 07:26:58', '2026-11-27 07:26:48'),
(77, 16, '$2y$10$tEcFHGdw9xQJ6cTN3rjqVe7TyQuvOr64OWwkH9GsvMzO.gLH21Gte', 'login', '2026-11-27 01:26:52', 0, '2026-11-27 08:17:01', '2026-11-27 08:16:52'),
(78, 18, '$2y$10$yhFP83eIgq1sG2PmJAe9aOTNXSeVmYv.MoaH66YrEqlkS8p3fmScC', 'login', '2026-11-27 16:04:48', 0, '2026-11-27 22:55:00', '2026-11-27 22:54:48'),
(79, 18, '$2y$10$JzdCX5UN9KJXOAEPGGIqI.DT0LS3NFye4hEiQDnV5EOiYhqgWrEy2', 'login', '2026-11-27 16:05:34', 0, '2026-11-27 22:55:37', '2026-11-27 22:55:34'),
(80, 18, '$2y$10$1bKrKZ..YPaNIOrADmB9MekvRkDCpwPKmrRJKIZFtudg9TmbeZPUy', 'login', '2026-11-27 16:05:37', 0, '2026-11-27 22:55:39', '2026-11-27 22:55:37'),
(81, 18, '$2y$10$clXOrLNagUr.GbGum.bOYOO5RgqPaQZnNCPzqAhM3MMeTFKEVhMZ.', 'login', '2026-11-27 16:05:39', 0, '2026-11-27 22:55:47', '2026-11-27 22:55:39'),
(82, 18, '$2y$10$JJpadNDPSIB/npy5UGD3.ucT90rQRlAifumsMGzXL5hl2FXnJY7IG', 'login', '2026-11-27 16:06:05', 0, '2026-11-27 22:56:07', '2026-11-27 22:56:05'),
(83, 18, '$2y$10$AQZU.ZmJr9jwVlzvQH0r0.GfRcMhRPlGisQ2f9F6sb9iFGRz89f1W', 'login', '2026-11-27 16:06:07', 0, '2026-11-27 22:56:15', '2026-11-27 22:56:07'),
(84, 18, '$2y$10$0Uc3AZ4eMoLmt/M9dsLQCe6WOfNso8K8D4EhKUjhqLy.FpY6EBmOW', 'login', '2026-11-27 16:21:16', 0, '2026-11-27 23:11:26', '2026-11-27 23:11:16'),
(85, 18, '$2y$10$X4xVgXjl2QxGk8tx9imEzuaOU98K3bHDaA87SM4kqgHUTfBSTo4fm', 'login', '2026-11-27 16:21:56', 0, '2026-11-27 23:12:04', '2026-11-27 23:11:56'),
(86, 18, '$2y$10$T27gBjS4KH.VatwrRDPj9OWDLHGdvkgVAsAndw0K8PowMR9cqdnzy', 'login', '2026-11-27 16:25:12', 0, '2026-11-27 23:15:20', '2026-11-27 23:15:12'),
(87, 18, '$2y$10$Z9PFT2jDvoUMEEcc5Q1wJeqcFg9dZMnDI7I/inV/gxvM8aTJx/qoq', 'login', '2026-11-27 16:26:13', 0, '2026-11-27 23:16:21', '2026-11-27 23:16:13'),
(88, 18, '$2y$10$6D4Kh2fL0C.6gIa.V93OQusJS.72XN9nH89bXfq8L.OH2ZCCVvptO', 'login', '2026-11-27 16:30:43', 0, '2026-11-27 23:20:51', '2026-11-27 23:20:43'),
(89, 18, '$2y$10$gG4boQ2g94xKazwJPKQ6deYZovOgLF0P4jokb20oepq63TV/nlOHG', 'login', '2026-11-27 16:37:17', 0, '2026-11-27 23:27:26', '2026-11-27 23:27:17'),
(90, 18, '$2y$10$EP5xWIvRin3VBDFcRzG7neB.J7zKqNpqWgu2e8XiybQWBKkxlxXEq', 'login', '2026-11-27 16:48:10', 0, '2026-11-27 23:38:19', '2026-11-27 23:38:10'),
(91, 18, '$2y$10$cl4jAp3OSDZbrJhuDJJaE.lrHEw66gLlSQ6olbDRz/aFg1uayM00a', 'login', '2026-11-27 16:49:46', 0, '2026-11-27 23:39:53', '2026-11-27 23:39:46'),
(92, 18, '$2y$10$BPwYpcdGMqMAzge7G6eLBOBelXAxHEc4RUhpBsy8CnXutUxsKbrjy', 'login', '2026-11-27 16:50:31', 0, '2026-11-27 23:40:40', '2026-11-27 23:40:31'),
(93, 18, '$2y$10$cnNwvmouxphig1.Io0TjdeP03zp.D23/vMxiyOwscphuvv5ZX/49K', 'login', '2026-11-27 16:53:31', 0, '2026-11-27 23:43:39', '2026-11-27 23:43:31'),
(94, 18, '$2y$10$TBJWTCfGGgKK4tTLrQToFeeVytMCBlEO5.DB0u/NcabO0LmAhDYie', 'login', '2026-11-27 16:56:00', 0, '2026-11-27 23:46:10', '2026-11-27 23:46:00'),
(95, 18, '$2y$10$IcbLctO7R8FYVRC9NcyrUekGF9Cme6g6pXdVqpOdTzwyRkDWLAtHq', 'login', '2026-11-28 00:40:17', 0, '2026-11-28 07:30:27', '2026-11-28 07:30:17'),
(96, 18, '$2y$10$I7sNm.U8YF8n/h1.AO7IIugnV//q0fdm/rvsG9smAIdIVgdnhpnW2', 'login', '2026-11-28 00:41:57', 0, '2026-11-28 07:32:06', '2026-11-28 07:31:57'),
(97, 18, '$2y$10$oojktu6nVyu1GzJWd/NfDu/EA7ebHVkq8LuM/O/xdjdPl2IZ5Ar/m', 'login', '2026-11-28 00:48:37', 0, '2026-11-28 07:38:39', '2026-11-28 07:38:37'),
(98, 18, '$2y$10$l5YEm35OiOmaMFyVYbabu.IFcg1YA2lchiBFJoWLBn.H8yJmZw8x2', 'login', '2026-11-28 00:48:39', 0, '2026-11-28 07:38:53', '2026-11-28 07:38:39'),
(99, 18, '$2y$10$8In.LTjWyn9EywRxuWvCwuzv2PBKWYqralKDHVE1HZZ20HZaADsMC', 'login', '2026-11-28 00:52:35', 0, '2026-11-28 07:42:44', '2026-11-28 07:42:35'),
(100, 18, '$2y$10$rkwujCXvIYnLC58k9AOyteB6Fj9X2.fJWaxiQt.T8KbQHudd/DD1y', 'login', '2026-11-28 01:02:58', 0, '2026-11-28 07:53:12', '2026-11-28 07:52:58'),
(101, 18, '$2y$10$qTLfaIJS04mIq73.FyLcO.RgIrAf0xomInfg5avRerNppOQ/34fHG', 'login', '2026-11-28 01:09:09', 0, '2026-11-28 07:59:19', '2026-11-28 07:59:09'),
(102, 18, '$2y$10$lH/2vR5KZDN0lEd/FPCiCekVtMZ3JeoOCpqDQzqhf0bt/JFmswpbW', 'login', '2026-11-28 01:13:36', 0, '2026-11-28 08:03:38', '2026-11-28 08:03:36'),
(103, 18, '$2y$10$jaiGzZ9I8VyGgJk57PBoBOdCajKkkou9V68Ll/9CBY5XWm/JVlMbm', 'login', '2026-11-28 01:13:38', 0, '2026-11-28 08:03:47', '2026-11-28 08:03:38'),
(104, 18, '$2y$10$A5Hv8LspCExs/ctwuUHRgONkoDEsi5SFLyI0kPNq7j8MLrJVcbiyi', 'login', '2026-11-28 01:15:00', 1, '2026-11-28 08:05:14', '2026-11-28 08:05:00'),
(105, 18, '$2y$10$ywNDGqLwgCUk4Uh0bRWHHeYUhYY9X4cxMtWkQzvi4Q2fGuN6SSJSK', 'login', '2026-11-28 13:20:17', 0, '2026-11-28 20:10:26', '2026-11-28 20:10:17'),
(106, 18, '$2y$10$zg6.CwvC7OFUuAfPGHgBNuNgSz17bPAwnL9mAyPR4nSoFIjhHk11q', 'login', '2026-11-28 13:45:20', 0, '2026-11-28 20:35:29', '2026-11-28 20:35:20'),
(107, 16, '$2y$10$uUDzdC1c81OtsRJvleI.he0hRYwzBfDRz5yaqte69NXAJ.G.RraUu', 'login', '2026-11-28 15:12:00', 0, '2026-11-28 22:02:12', '2026-11-28 22:02:00'),
(108, 18, '$2y$10$BIE/h.xpDGRx0aNh0pzEWuMsgiZPdvcCXaciR80CWHIVFdsQcd9HS', 'login', '2026-11-28 15:14:50', 0, '2026-11-28 22:04:57', '2026-11-28 22:04:50'),
(109, 18, '$2y$10$x8CYgz/dzDM6lyK1bEZDJuOz4iAMRLMn.NBrc.LI5mfDHfrPmA.n6', 'login', '2026-11-28 15:23:55', 0, '2026-11-28 22:14:03', '2026-11-28 22:13:55'),
(110, 18, '$2y$10$HYNu5RgNBA0NmcUlQ1zVkeL426pJM6YnP2JOqGHGzRmybwOJ9v0Uy', 'login', '2026-11-28 16:52:12', 0, '2026-11-28 23:42:52', '2026-11-28 23:42:12'),
(111, 18, '$2y$10$rvxgWy6.LCH6SjpcbrXlEeGsOhLg0rZPITS1E6MG5TB3wu1x1Q.7q', 'login', '2026-11-28 17:33:42', 0, '2026-11-29 00:24:01', '2026-11-29 00:23:42'),
(112, 18, '$2y$10$C6ZgKCQxOH7EwZHdLe3/xOePQJIFXPukDj5LLeyKiYGSaZLsYK5P6', 'login', '2026-11-28 18:17:05', 0, '2026-11-29 01:07:14', '2026-11-29 01:07:05'),
(113, 18, '$2y$10$l6vCgp9GnP3peVNQauqz1eO4V9IfcFVVig6eQn9zLZAsrEShqeDQa', 'login', '2026-11-28 18:28:08', 0, '2026-11-29 01:18:15', '2026-11-29 01:18:08'),
(114, 18, '$2y$10$c1g0TJZps.SuiWPW2Y8FyerMNUjQPhpQaGm6GJoUJZzIWFTXXAEiq', 'login', '2026-11-28 18:50:40', 0, '2026-11-29 01:40:46', '2026-11-29 01:40:40'),
(115, 18, '$2y$10$sXYsR8tFC0.3I85pxbYIA.u8Lzw7L8HcpUAJIIAguc4JHle9X8wOG', 'login', '2026-11-28 19:09:33', 0, '2026-11-29 01:59:41', '2026-11-29 01:59:33'),
(116, 18, '$2y$10$d/4UneY0YAVHv0HI.bMFkuuNLtn6EVk7ME51YfJR1TWwfncbAP7GW', 'login', '2026-11-28 20:13:58', 0, '2026-11-29 03:04:05', '2026-11-29 03:03:58'),
(117, 18, '$2y$10$ER2A7bNby5V0SgP4OlsUkuMURbFA7RaJmlIDuepT1DDgckqxJkZE.', 'login', '2026-11-28 20:30:46', 1, '2026-11-29 03:21:00', '2026-11-29 03:20:46');

-- --------------------------------------------------------

--
-- Table structure for table `authorized_employees`
--

CREATE TABLE `authorized_employees` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `employee_id` varchar(50) NOT NULL,
  `role` enum('instructor','coordinator') NOT NULL,
  `department` varchar(150) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `class_groups`
--

CREATE TABLE `class_groups` (
  `id` int(11) NOT NULL,
  `subject_id` int(11) NOT NULL,
  `name` varchar(80) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `employee_profiles`
--

CREATE TABLE `employee_profiles` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `employee_id` varchar(50) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `department` varchar(150) NOT NULL,
  `academic_rank` varchar(50) DEFAULT NULL,
  `designation` varchar(150) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `employee_profiles`
--

INSERT INTO `employee_profiles` (`id`, `user_id`, `employee_id`, `first_name`, `middle_name`, `last_name`, `department`, `academic_rank`, `designation`, `created_at`) VALUES
(7, 18, 'ADMIN-001', 'Your', NULL, 'Name', 'Administration', NULL, NULL, '2026-11-27 22:49:58');

-- --------------------------------------------------------

--
-- Table structure for table `enrollments`
--

CREATE TABLE `enrollments` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `subject_id` int(11) NOT NULL,
  `grade` decimal(3,2) DEFAULT NULL,
  `attendance` decimal(5,2) DEFAULT NULL,
  `enrolled_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `enrollments`
--

INSERT INTO `enrollments` (`id`, `user_id`, `subject_id`, `grade`, `attendance`, `enrolled_at`) VALUES
(35, 18, 256912983, NULL, NULL, '2026-11-28 20:04:13');

-- --------------------------------------------------------

--
-- Table structure for table `group_members`
--

CREATE TABLE `group_members` (
  `group_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `subject_id` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `group_scores`
--

CREATE TABLE `group_scores` (
  `group_id` int(11) NOT NULL,
  `activity_id` int(11) NOT NULL,
  `score` double NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `privacy_settings`
--

CREATE TABLE `privacy_settings` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `profile_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `about_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `contact_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `family_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'private',
  `address_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'private',
  `academic_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `achievement_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `hobbies_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `organizations_visibility` enum('public','school_only','private') NOT NULL DEFAULT 'school_only',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `privacy_settings`
--

INSERT INTO `privacy_settings` (`id`, `user_id`, `profile_visibility`, `about_visibility`, `contact_visibility`, `family_visibility`, `address_visibility`, `academic_visibility`, `achievement_visibility`, `hobbies_visibility`, `organizations_visibility`, `updated_at`) VALUES
(43, 16, 'school_only', 'school_only', 'school_only', 'private', 'private', 'school_only', 'school_only', 'school_only', 'school_only', '2026-10-19 21:37:12');

-- --------------------------------------------------------

--
-- Table structure for table `profile_settings`
--

CREATE TABLE `profile_settings` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `show_about` tinyint(1) NOT NULL DEFAULT 1,
  `show_education` tinyint(1) NOT NULL DEFAULT 1,
  `show_accomplishments` tinyint(1) NOT NULL DEFAULT 1,
  `show_hobbies` tinyint(1) NOT NULL DEFAULT 1,
  `show_organizations` tinyint(1) NOT NULL DEFAULT 1,
  `show_experiences` tinyint(1) NOT NULL DEFAULT 1,
  `completion_preference` enum('manual','automatic') NOT NULL DEFAULT 'automatic',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `profile_settings`
--

INSERT INTO `profile_settings` (`id`, `user_id`, `show_about`, `show_education`, `show_accomplishments`, `show_hobbies`, `show_organizations`, `show_experiences`, `completion_preference`, `updated_at`) VALUES
(10, 11, 1, 1, 1, 1, 1, 1, 'automatic', '2026-10-16 19:21:55');

-- --------------------------------------------------------

--
-- Table structure for table `student_profiles`
--

CREATE TABLE `student_profiles` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `student_id` varchar(50) DEFAULT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `suffix` varchar(30) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `birthdate` date DEFAULT NULL,
  `gender` varchar(50) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `program` varchar(150) DEFAULT NULL,
  `year_level` varchar(50) DEFAULT NULL,
  `section` varchar(100) DEFAULT NULL,
  `college` varchar(150) DEFAULT NULL,
  `campus` varchar(150) DEFAULT NULL,
  `profile_photo` varchar(255) DEFAULT NULL,
  `about_me` text DEFAULT NULL,
  `profile_completion` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `student_profiles`
--

INSERT INTO `student_profiles` (`id`, `user_id`, `student_id`, `first_name`, `middle_name`, `last_name`, `suffix`, `phone`, `birthdate`, `gender`, `address`, `program`, `year_level`, `section`, `college`, `campus`, `profile_photo`, `about_me`, `profile_completion`, `created_at`, `updated_at`) VALUES
(18, 11, NULL, 'Test', 'Evaluate', 'First', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0, '2026-10-16 19:21:55', '2026-10-16 19:21:55'),
(27, 16, '240101439', 'Danniel', 'Secillano', 'Miralles', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0, '2026-10-19 21:37:12', '2026-11-29 00:11:37');

-- --------------------------------------------------------

--
-- Table structure for table `subjects`
--

CREATE TABLE `subjects` (
  `id` int(11) NOT NULL,
  `code` varchar(20) NOT NULL,
  `title` varchar(150) NOT NULL,
  `units` tinyint(4) NOT NULL DEFAULT 3,
  `schedule` varchar(60) NOT NULL,
  `semester` varchar(20) NOT NULL DEFAULT '2nd Semester',
  `school_year` varchar(20) NOT NULL DEFAULT '2025-2026',
  `join_code` varchar(8) DEFAULT NULL,
  `instructor_id` int(11) DEFAULT NULL,
  `section` varchar(30) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `subjects`
--

INSERT INTO `subjects` (`id`, `code`, `title`, `units`, `schedule`, `semester`, `school_year`, `join_code`, `instructor_id`, `section`) VALUES
(256912983, 'DCIT_23', 'Computer Programming 2', 3, '', '1st Semester', '2025-2026', 'Y56T27', 18, 'BSCS2B');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('student','instructor','coordinator','administrator') NOT NULL DEFAULT 'student',
  `account_status` enum('pending','active','archived','deactivated','suspended') NOT NULL DEFAULT 'pending',
  `email_verified` tinyint(1) NOT NULL DEFAULT 0,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `email`, `password_hash`, `role`, `account_status`, `email_verified`, `last_login_at`, `created_at`, `updated_at`) VALUES
(16, 'danniel.miralles@cvsu.edu.ph', '$2y$10$dean0Hqjy2xlwzSCE7LEHO4HD0YNYvUVPeZ/JNMc2RTQifs4HHF0W', 'student', 'active', 1, NULL, '2026-10-19 21:37:12', '2026-10-19 21:37:17'),
(18, 'admin@cvsu.edu.ph', '$2y$10$ds9Wfxdd0igzZ4nR6MAI1eMTQGiqfrLY5cN/NTXNc9G.MAuQfdHfq', 'administrator', 'active', 1, NULL, '2026-11-27 22:42:13', '2026-11-27 22:42:13');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `activities`
--
ALTER TABLE `activities`
  ADD PRIMARY KEY (`id`),
  ADD KEY `subject_id` (`subject_id`);

--
-- Indexes for table `activity_scores`
--
ALTER TABLE `activity_scores`
  ADD PRIMARY KEY (`activity_id`,`user_id`),
  ADD KEY `activity_scores_ibfk_2` (`user_id`);

--
-- Indexes for table `authentication_codes`
--
ALTER TABLE `authentication_codes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_auth_user_purpose` (`user_id`,`purpose`);

--
-- Indexes for table `authorized_employees`
--
ALTER TABLE `authorized_employees`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_email` (`email`),
  ADD UNIQUE KEY `uq_employee_id` (`employee_id`);

--
-- Indexes for table `class_groups`
--
ALTER TABLE `class_groups`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `employee_profiles`
--
ALTER TABLE `employee_profiles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `user_id` (`user_id`),
  ADD UNIQUE KEY `employee_id` (`employee_id`);

--
-- Indexes for table `enrollments`
--
ALTER TABLE `enrollments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_subject` (`user_id`,`subject_id`),
  ADD KEY `subject_id` (`subject_id`);

--
-- Indexes for table `group_members`
--
ALTER TABLE `group_members`
  ADD PRIMARY KEY (`group_id`,`user_id`),
  ADD UNIQUE KEY `one_group_per_subject` (`subject_id`,`user_id`);

--
-- Indexes for table `group_scores`
--
ALTER TABLE `group_scores`
  ADD PRIMARY KEY (`group_id`,`activity_id`);

--
-- Indexes for table `privacy_settings`
--
ALTER TABLE `privacy_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `user_id` (`user_id`);

--
-- Indexes for table `profile_settings`
--
ALTER TABLE `profile_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `user_id` (`user_id`);

--
-- Indexes for table `student_profiles`
--
ALTER TABLE `student_profiles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `user_id` (`user_id`),
  ADD UNIQUE KEY `student_id` (`student_id`);

--
-- Indexes for table `subjects`
--
ALTER TABLE `subjects`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_join_code` (`join_code`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `activities`
--
ALTER TABLE `activities`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=28;

--
-- AUTO_INCREMENT for table `authentication_codes`
--
ALTER TABLE `authentication_codes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=118;

--
-- AUTO_INCREMENT for table `authorized_employees`
--
ALTER TABLE `authorized_employees`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `class_groups`
--
ALTER TABLE `class_groups`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `employee_profiles`
--
ALTER TABLE `employee_profiles`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `enrollments`
--
ALTER TABLE `enrollments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=37;

--
-- AUTO_INCREMENT for table `privacy_settings`
--
ALTER TABLE `privacy_settings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `profile_settings`
--
ALTER TABLE `profile_settings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `student_profiles`
--
ALTER TABLE `student_profiles`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=29;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=19;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `activities`
--
ALTER TABLE `activities`
  ADD CONSTRAINT `activities_ibfk_1` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `activity_scores`
--
ALTER TABLE `activity_scores`
  ADD CONSTRAINT `activity_scores_ibfk_1` FOREIGN KEY (`activity_id`) REFERENCES `activities` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `activity_scores_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `employee_profiles`
--
ALTER TABLE `employee_profiles`
  ADD CONSTRAINT `employee_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `enrollments`
--
ALTER TABLE `enrollments`
  ADD CONSTRAINT `enrollments_ibfk_1` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `group_members`
--
ALTER TABLE `group_members`
  ADD CONSTRAINT `group_members_ibfk_1` FOREIGN KEY (`group_id`) REFERENCES `class_groups` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `group_scores`
--
ALTER TABLE `group_scores`
  ADD CONSTRAINT `group_scores_ibfk_1` FOREIGN KEY (`group_id`) REFERENCES `class_groups` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
