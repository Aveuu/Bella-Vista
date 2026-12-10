-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 03, 2026 at 07:16 AM
-- Server version: 10.11.19-MariaDB
-- PHP Version: 8.5.13

CREATE DATABASE IF NOT EXISTS `bellavista_db`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `bellavista_db`;

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `bellavista_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `activity_logs`
--

CREATE TABLE `activity_logs` (
  `log_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `role` varchar(30) NOT NULL,
  `action` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `activity_logs`
--

INSERT INTO `activity_logs` (`log_id`, `user_id`, `role`, `action`, `created_at`) VALUES
(1, 19, 'front_desk', 'Updated Room C lifecycle to Vacant and Ready (VR) / VCI', '2026-12-03 04:37:02'),
(2, 19, 'front_desk', 'Updated FR1 lifecycle to Vacant and Ready (VR) / VCI', '2026-12-03 04:37:09'),
(3, 27, 'guest', 'Submitted booking BV-20261202-541DB (Method: GCash QR, Ref: 1234567889999)', '2026-12-02 04:20:35'),
(4, 18, 'manager', 'Verified GCash QR payment (Ref: 1234567889999) and confirmed booking BV-20261202-541DB', '2026-12-02 04:22:43'),
(5, 18, 'manager', 'Confirmed 100% Full Payment at Check-In for BV-20261202-541DB (Ramil B. Inzon Jr. - Front Desk Cash / QR)', '2026-12-02 04:25:44'),
(6, 18, 'manager', 'Sent Front Desk notification: CHECKED-IN ACTIVE: Room A — Ramil B. Inzon Jr.', '2026-12-02 04:25:58'),
(7, 18, 'manager', 'Approved Check-In for BV-20261202-541DB (Room A -> Occupied Clean OC)', '2026-12-02 04:26:04'),
(8, 19, 'front_desk', 'Front Desk acknowledged manager alert #1', '2026-12-02 04:26:24'),
(9, 18, 'manager', 'Sent Front Desk notification: Guest Request: Food & Room Service Order', '2026-12-02 04:28:49'),
(10, 19, 'front_desk', 'Marked guest request #2 as on_the_way', '2026-12-02 04:30:23'),
(11, 19, 'front_desk', 'Marked guest request #2 as delivered', '2026-12-02 04:31:17'),
(12, 19, 'front_desk', 'Front Desk logged in', '2026-12-03 04:00:58'),
(13, 1, 'owner', 'Owner logged in', '2026-12-03 04:02:05'),
(14, 1, 'owner', 'Owner unlocked password for account: owner@bellavista.com', '2026-12-03 04:02:59'),
(15, 1, 'owner', 'Owner unlocked password for account: staff1@bellavista.com', '2026-12-03 04:03:15'),
(16, 1, 'owner', 'Owner unlocked password for account: staff@bellavista.com', '2026-12-03 04:03:42'),
(17, 1, 'owner', 'Revoked front_desk account: Jhayfer Marie (staff1@bellavista.com)', '2026-12-03 04:03:58'),
(18, 19, 'front_desk', 'Reported 3. Damage Policy (₱1,000.00) + 4. No Smoking Policy (₱2,000.00) on Room A (BV-20261202-541DB) — Total Fine: ₱3,000.00', '2026-12-03 04:10:16'),
(19, 18, 'manager', 'Approved ₱3,000.00 damage proof & fine for BV-20261202-541DB (Ramil B. Inzon Jr.)', '2026-12-03 04:13:21'),
(20, 18, 'manager', 'Settled ₱3,000.00 fine/balance for BV-20261202-541DB (Ramil B. Inzon Jr.); cumulative fine paid: ₱3,000.00', '2026-12-03 04:15:14'),
(21, 19, 'front_desk', 'Updated Room A lifecycle to Vacant and Ready (VR) / VCI', '2026-12-03 04:16:00'),
(22, 18, 'manager', 'Approved Check-Out for BV-20261202-541DB (Room A -> Vacant and Ready VR/VCI)', '2026-12-03 04:16:06'),
(23, 19, 'front_desk', 'Reported Major Repair for Room A (Sent to Manager)', '2026-12-03 04:18:12'),
(24, 18, 'manager', 'Confirmed Major Repair #1 (Room A) and forwarded to Owner', '2026-12-03 04:19:42'),
(25, 19, 'front_desk', 'Reported Major Repair for Room A (Sent to Manager)', '2026-12-03 04:20:08'),
(26, 18, 'manager', 'Confirmed Major Repair #2 (Room A) and forwarded to Owner', '2026-12-03 04:20:39'),
(27, 27, 'guest', 'Submitted 5-star review for Room A', '2026-12-03 04:25:58');

-- --------------------------------------------------------

--
-- Table structure for table `bookings`
--

CREATE TABLE `bookings` (
  `booking_id` int(11) NOT NULL,
  `booking_ref` varchar(25) NOT NULL,
  `guest_id` int(11) DEFAULT NULL,
  `guest_name` varchar(120) NOT NULL,
  `guest_email` varchar(120) NOT NULL,
  `guest_phone` varchar(30) NOT NULL,
  `room_id` int(11) NOT NULL,
  `check_in` date NOT NULL,
  `check_out` date NOT NULL,
  `num_guests` int(11) NOT NULL,
  `num_adults` int(11) NOT NULL DEFAULT 1,
  `num_children` int(11) NOT NULL DEFAULT 0,
  `arrival_time` varchar(50) DEFAULT '2:00 PM (Standard)',
  `grand_total` decimal(10,2) NOT NULL,
  `downpayment` decimal(10,2) NOT NULL,
  `payment_method` varchar(50) NOT NULL DEFAULT 'GCash QR',
  `payment_ref_no` varchar(80) NOT NULL,
  `payment_proof_path` varchar(255) DEFAULT NULL,
  `payment_verified` tinyint(1) NOT NULL DEFAULT 0,
  `verified_at` datetime DEFAULT NULL,
  `special_requests` text DEFAULT NULL,
  `status` enum('pending_verification','confirmed','checked_in','checked_out','cancelled') DEFAULT 'pending_verification',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `booking_source` enum('online','walk_in') NOT NULL DEFAULT 'online',
  `inspection_status` varchar(50) NOT NULL DEFAULT 'not_inspected',
  `inspection_notes` text DEFAULT NULL,
  `inspected_by` int(11) DEFAULT NULL,
  `inspected_at` datetime DEFAULT NULL,
  `damage_fee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `damage_proof_path` varchar(255) DEFAULT NULL,
  `checked_in_at` datetime DEFAULT NULL,
  `checked_out_at` datetime DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `cancel_reason` varchar(255) DEFAULT NULL,
  `refund_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `refund_status` enum('none','eligible_full','partial','non_refundable','refunded') NOT NULL DEFAULT 'none',
  `smoking_fine` decimal(10,2) NOT NULL DEFAULT 0.00,
  `policy_violated` varchar(120) DEFAULT NULL,
  `extra_pax_count` int(11) NOT NULL DEFAULT 0,
  `extra_pax_fee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `fine_payment_ref_no` varchar(50) DEFAULT NULL,
  `fine_payment_proof_path` varchar(255) DEFAULT NULL,
  `fine_settled` tinyint(1) NOT NULL DEFAULT 0,
  `fine_approved` tinyint(1) NOT NULL DEFAULT 0,
  `fine_paid_at` datetime DEFAULT NULL,
  `fine_paid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `security_deposit_amount` decimal(10,2) NOT NULL DEFAULT 2000.00,
  `security_deposit_status` enum('uncollected','collected','refund_due','refunded','deducted') NOT NULL DEFAULT 'uncollected',
  `security_deposit_collected_at` datetime DEFAULT NULL,
  `security_deposit_method` varchar(50) DEFAULT NULL,
  `security_deposit_reference` varchar(80) DEFAULT NULL,
  `security_deposit_deduction` decimal(10,2) NOT NULL DEFAULT 0.00,
  `security_deposit_refund_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `security_deposit_refund_method` varchar(50) DEFAULT NULL,
  `security_deposit_refund_reference` varchar(80) DEFAULT NULL,
  `security_deposit_settled_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `bookings`
--

INSERT INTO `bookings` (`booking_id`, `booking_ref`, `guest_id`, `guest_name`, `guest_email`, `guest_phone`, `room_id`, `check_in`, `check_out`, `num_guests`, `num_adults`, `num_children`, `arrival_time`, `grand_total`, `downpayment`, `payment_method`, `payment_ref_no`, `payment_proof_path`, `payment_verified`, `verified_at`, `special_requests`, `status`, `created_at`, `booking_source`, `inspection_status`, `inspection_notes`, `inspected_by`, `inspected_at`, `damage_fee`, `damage_proof_path`, `checked_in_at`, `checked_out_at`, `cancelled_at`, `cancel_reason`, `refund_amount`, `refund_status`, `smoking_fine`, `policy_violated`, `extra_pax_count`, `extra_pax_fee`, `fine_payment_ref_no`, `fine_payment_proof_path`, `fine_settled`, `fine_approved`, `fine_paid_at`, `fine_paid_amount`) VALUES
(1, 'BV-20261202-541DB', 27, 'Ramil B. Inzon Jr.', 'ramilinzon@gmail.com', '09123456767', 1, '2026-12-02', '2026-12-03', 3, 3, 0, '2:00 PM (Standard Check-In)', 4500.00, 4500.00, 'GCash QR', '1234567889999', 'uploads/receipts/receipt_1796185235_ede67c.jpg', 1, '2026-12-02 12:22:43', '[Categories: Anniversary / Celebration Setup]', 'checked_out', '2026-12-02 04:20:35', 'online', 'approved', '[3. Damage Policy (₱1,000.00) + 4. No Smoking Policy (₱2,000.00)] ramilkaiswhdhbdujgsudshcbhxx [Manager Approved Damage Proof & Fine (Tier-1 <= ₱5,000): ₱3,000.00]', 19, '2026-12-03 12:16:00', 1000.00, 'uploads/damages/policy_BV-20261202-541DB_1796271016.jpg', '2026-12-02 12:26:04', '2026-12-03 12:16:06', NULL, NULL, 0.00, 'none', 2000.00, '3. Damage Policy (₱1,000.00) + 4. No Smoking Policy (₱2,000.00)', 1, 1000.00, '2222222222222', 'uploads/receipts/fine_qr_1796271244_f87198.jpg', 1, 1, '2026-12-03 12:15:14', 3000.00);

-- --------------------------------------------------------

--
-- Table structure for table `guest_messages`
--

CREATE TABLE `guest_messages` (
  `message_id` int(11) NOT NULL,
  `booking_ref` varchar(50) DEFAULT NULL,
  `guest_name` varchar(100) NOT NULL,
  `guest_email` varchar(100) NOT NULL,
  `subject` varchar(150) NOT NULL,
  `message` text NOT NULL,
  `status` enum('unread','read','forwarded') NOT NULL DEFAULT 'unread',
  `staff_status` varchar(30) DEFAULT NULL,
  `staff_note` text DEFAULT NULL,
  `forwarded_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `guest_messages`
--

INSERT INTO `guest_messages` (`message_id`, `booking_ref`, `guest_name`, `guest_email`, `subject`, `message`, `status`, `staff_status`, `staff_note`, `forwarded_at`, `created_at`) VALUES
(1, 'BV-20261202-541DB', 'Ramil B. Inzon Jr.', 'ramilinzon@gmail.com', 'Guest Request: Food & Room Service Order', 'iced tea', 'forwarded', 'delivered', 'Your requested order/service has been delivered to your room.', '2026-12-02 12:28:49', '2026-12-02 04:28:25');

-- --------------------------------------------------------

--
-- Table structure for table `major_repair_requests`
--

CREATE TABLE `major_repair_requests` (
  `repair_id` int(11) NOT NULL,
  `room_id` int(11) NOT NULL,
  `room_code` varchar(50) NOT NULL,
  `reported_by` int(11) DEFAULT NULL,
  `reported_by_name` varchar(120) DEFAULT NULL,
  `issue_description` text NOT NULL,
  `status` enum('pending_manager','pending_owner','approved_maintenance','rejected','resolved') NOT NULL DEFAULT 'pending_manager',
  `manager_id` int(11) DEFAULT NULL,
  `manager_notes` text DEFAULT NULL,
  `manager_confirmed_at` datetime DEFAULT NULL,
  `owner_id` int(11) DEFAULT NULL,
  `owner_notes` text DEFAULT NULL,
  `owner_approved_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `major_repair_requests`
--

INSERT INTO `major_repair_requests` (`repair_id`, `room_id`, `room_code`, `reported_by`, `reported_by_name`, `issue_description`, `status`, `manager_id`, `manager_notes`, `manager_confirmed_at`, `owner_id`, `owner_notes`, `owner_approved_at`, `resolved_at`, `created_at`) VALUES
(1, 1, 'Room A', 19, 'Front Desk Staff', 'Major repair needed reported by staff.', 'pending_owner', 18, 'bathroom', '2026-12-03 12:19:42', NULL, NULL, NULL, NULL, '2026-12-03 04:18:12'),
(2, 1, 'Room A', 19, 'Front Desk Staff', 'bathroom pa rin', 'approved_maintenance', 18, '', '2026-12-03 12:20:39', 1, 'ok.', '2026-12-03 12:21:30', NULL, '2026-12-03 04:20:08');

-- --------------------------------------------------------

--
-- Table structure for table `owner_manager_messages`
--

CREATE TABLE `owner_manager_messages` (
  `msg_id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `sender_role` enum('owner','manager') NOT NULL,
  `recipient_role` enum('owner','manager') NOT NULL,
  `subject` varchar(150) NOT NULL,
  `message` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `owner_manager_messages`
--

INSERT INTO `owner_manager_messages` (`msg_id`, `sender_id`, `sender_role`, `recipient_role`, `subject`, `message`, `is_read`, `read_at`, `created_at`) VALUES
(1, 19, '', 'manager', 'Staff Update [ON THE WAY] — Ref: BV-20261202-541DB', 'Staff Front Desk Staff marked guest request (BV-20261202-541DB) as ON THE WAY.\nStaff Note to Guest: \"meron po.\"', 0, NULL, '2026-12-02 04:30:23'),
(2, 19, '', 'manager', 'Staff Update [DELIVERED] — Ref: BV-20261202-541DB', 'Staff Front Desk Staff marked guest request (BV-20261202-541DB) as DELIVERED.\nStaff Note to Guest: \"Your requested order/service has been delivered to your room.\"', 0, NULL, '2026-12-02 04:31:17'),
(3, 19, '', 'manager', 'Inspection Policy Violation: Room A (BV-20261202-541DB)', 'Staff reported 3. Damage Policy (₱1,000.00) + 4. No Smoking Policy (₱2,000.00) for Ramil B. Inzon Jr. (BV-20261202-541DB in Room A). Total Fine Billed: ₱3,000.00 — Details: ramilkaiswhdhbdujgsudshcbhxx', 0, NULL, '2026-12-03 04:10:16'),
(4, 27, '', 'manager', 'QR Fine/Balance Payment Submitted (BV-20261202-541DB)', 'Guest submitted QR payment Ref #2222222222222 for check-out fine/balance settlement. Please review and verify first.', 0, NULL, '2026-12-03 04:14:04'),
(5, 19, '', 'manager', 'Ready for Check-Out Approval: Room A (BV-20261202-541DB)', 'Staff updated Room A (Ramil B. Inzon Jr.) to After Inspection: Vacant and Ready (VR / VCI). Manager can now Approve Check-Out.', 0, NULL, '2026-12-03 04:16:00'),
(6, 19, '', 'manager', 'Major Repair Alert: Room A (Needs Manager Confirmation)', 'Staff Front Desk Staff reported a major repair for Room A: \"Major repair needed reported by staff.\". Please confirm and forward to Owner.', 0, NULL, '2026-12-03 04:18:12'),
(7, 18, 'manager', 'owner', 'Major Repair Approval Needed: Room A', 'Staff Report: Major repair needed reported by staff. | Manager Note: bathroom. Please approve in Owner Dashboard to set Room A to Under Maintenance.', 0, NULL, '2026-12-03 04:19:42'),
(8, 19, '', 'manager', 'Major Repair Alert: Room A (Needs Manager Confirmation)', 'Staff Front Desk Staff reported a major repair for Room A: \"bathroom pa rin\". Please confirm and forward to Owner.', 0, NULL, '2026-12-03 04:20:08'),
(9, 18, 'manager', 'owner', 'Major Repair Approval Needed: Room A', 'Staff Report: bathroom pa rin | Manager Note: . Please approve in Owner Dashboard to set Room A to Under Maintenance.', 0, NULL, '2026-12-03 04:20:39');

-- --------------------------------------------------------

--
-- Table structure for table `password_resets`
--

CREATE TABLE `password_resets` (
  `id` int(11) NOT NULL,
  `email` varchar(190) NOT NULL,
  `token_hash` varchar(255) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payment_settings`
--

CREATE TABLE `payment_settings` (
  `setting_id` int(11) NOT NULL,
  `account_name` varchar(120) NOT NULL,
  `account_number` varchar(50) NOT NULL,
  `downpayment_percent` int(11) DEFAULT 50,
  `qr_image_path` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `payment_settings`
--

INSERT INTO `payment_settings` (`setting_id`, `account_name`, `account_number`, `downpayment_percent`, `qr_image_path`) VALUES
(1, 'Bella Vista Hotel & Events', '0961-848-6540', 50, 'uploads/qr_1795588111.jpg');

-- --------------------------------------------------------

--
-- Table structure for table `rooms`
--

CREATE TABLE `rooms` (
  `room_id` int(11) NOT NULL,
  `room_code` varchar(30) NOT NULL,
  `room_type` enum('Standard Room','Family Room','Event Hall') NOT NULL,
  `base_rate` decimal(10,2) NOT NULL,
  `base_capacity` int(11) NOT NULL,
  `max_capacity` int(11) NOT NULL,
  `extra_person_rate` decimal(10,2) DEFAULT 0.00,
  `status` enum('available','maintenance') DEFAULT 'available',
  `housekeeping_status` enum('VD','VD_IN_PROGRESS','VC','VR','OOS','OOO') NOT NULL DEFAULT 'VR',
  `housekeeping_notes` varchar(255) DEFAULT NULL,
  `housekeeping_updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `rooms`
--

INSERT INTO `rooms` (`room_id`, `room_code`, `room_type`, `base_rate`, `base_capacity`, `max_capacity`, `extra_person_rate`, `status`, `housekeeping_status`, `housekeeping_notes`, `housekeeping_updated_at`) VALUES
(1, 'Room A', 'Standard Room', 3500.00, 2, 3, 1000.00, 'maintenance', 'OOO', 'Under Maintenance (Owner Approved): bathroom pa rin', '2026-12-03 12:21:30'),
(2, 'Room B', 'Standard Room', 3500.00, 2, 3, 1000.00, 'available', 'VR', NULL, NULL),
(3, 'Room C', 'Standard Room', 3500.00, 2, 3, 1000.00, 'available', 'VR', NULL, NULL),
(4, 'FR1', 'Family Room', 6000.00, 5, 5, 0.00, 'available', 'VR', NULL, NULL),
(5, 'FR2', 'Family Room', 6000.00, 5, 5, 0.00, 'available', 'VR', NULL, NULL),
(6, 'FR3', 'Family Room', 6000.00, 5, 5, 0.00, 'available', 'VR', NULL, NULL),
(7, 'Grand Hall', 'Event Hall', 15000.00, 30, 40, 500.00, 'available', 'VR', NULL, NULL),
(8, 'VIP 1', '', 9500.00, 2, 4, 1500.00, 'available', 'VR', NULL, NULL),
(9, 'VIP 2', '', 9500.00, 2, 4, 1500.00, 'available', 'VR', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `room_reviews`
--

CREATE TABLE `room_reviews` (
  `review_id` int(11) NOT NULL,
  `room_category` varchar(30) NOT NULL,
  `room_code` varchar(50) DEFAULT NULL,
  `guest_id` int(11) DEFAULT NULL,
  `guest_name` varchar(120) NOT NULL,
  `guest_email` varchar(150) NOT NULL,
  `rating` tinyint(4) NOT NULL CHECK (`rating` between 1 and 5),
  `comment` text NOT NULL,
  `is_verified_stay` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `room_reviews`
--

INSERT INTO `room_reviews` (`review_id`, `room_category`, `room_code`, `guest_id`, `guest_name`, `guest_email`, `rating`, `comment`, `is_verified_stay`, `created_at`) VALUES
(1, 'standard', 'Room A', 27, 'Ramil B. Inzon Jr.', 'ramilinzon@gmail.com', 5, 'good.', 1, '2026-12-03 04:25:58');

-- --------------------------------------------------------

--
-- Table structure for table `room_waitlist`
--

CREATE TABLE `room_waitlist` (
  `waitlist_id` int(11) NOT NULL,
  `guest_id` int(11) DEFAULT NULL,
  `guest_name` varchar(120) NOT NULL,
  `guest_email` varchar(150) NOT NULL,
  `room_id` int(11) NOT NULL,
  `check_in` date NOT NULL,
  `check_out` date NOT NULL,
  `num_guests` int(11) NOT NULL DEFAULT 1,
  `status` enum('waiting','notified','booked','cancelled') NOT NULL DEFAULT 'waiting',
  `notified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `staff_notifications`
--

CREATE TABLE `staff_notifications` (
  `notif_id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `target_role` enum('front_desk','all') NOT NULL DEFAULT 'front_desk',
  `booking_ref` varchar(50) DEFAULT NULL,
  `title` varchar(150) NOT NULL,
  `body` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `action_taken` varchar(30) DEFAULT NULL,
  `acknowledged_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `staff_notifications`
--

INSERT INTO `staff_notifications` (`notif_id`, `sender_id`, `target_role`, `booking_ref`, `title`, `body`, `is_read`, `action_taken`, `acknowledged_at`, `created_at`) VALUES
(1, 18, 'front_desk', 'BV-20261202-541DB', 'CHECKED-IN ACTIVE: Room A — Ramil B. Inzon Jr.', 'Guest Ramil B. Inzon Jr. (BV-20261202-541DB) is now CHECKED IN at Room A. Room status is Occupied Clean (OC). Please provide in-stay housekeeping/concierge support and hold room lifecycle turnover until check-out.', 1, NULL, '2026-12-02 12:26:24', '2026-12-02 04:25:58'),
(2, 18, 'front_desk', 'BV-20261202-541DB', 'Guest Request: Food & Room Service Order', 'Guest Ramil B. Inzon Jr. wrote:\niced tea', 1, 'delivered', '2026-12-02 12:31:17', '2026-12-02 04:28:49'),
(3, 0, 'front_desk', 'BV-20261202-541DB', 'Damage Proof & Fine Approved: Room A', 'Manager APPROVED the ₱3,000.00 damage proof & fine for Ramil B. Inzon Jr. (BV-20261202-541DB in Room A). Added to guest check-out bill.', 0, NULL, NULL, '2026-12-03 04:13:21'),
(4, 0, '', 'BV-20261202-541DB', 'QR Fine/Balance Payment Submitted (BV-20261202-541DB)', 'Guest submitted QR payment Ref #2222222222222 for check-out fine/balance settlement. Please review and verify first.', 0, NULL, NULL, '2026-12-03 04:14:04'),
(5, 0, 'front_desk', 'BV-20261202-541DB', 'Check-Out Approved: Room A (VR / VCI)', 'Guest Ramil B. Inzon Jr. check-out approved for Room A. Room is now Vacant and Ready (VR / VCI) for the next guest.', 0, NULL, NULL, '2026-12-03 04:16:06');

-- --------------------------------------------------------

--
-- Role-specific user table structures
--

CREATE TABLE `user_guest` (
  `user_id` int(11) NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(190) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'guest',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `staff_pass_vault` text DEFAULT NULL,
  `birthday` date DEFAULT NULL,
  `id_front_path` varchar(255) DEFAULT NULL,
  `id_back_path` varchar(255) DEFAULT NULL,
  `id_verified_at` datetime DEFAULT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `middle_initial` varchar(20) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `suffix` varchar(20) DEFAULT NULL,
  `password_vault` text DEFAULT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `user_staff` LIKE `user_guest`;
CREATE TABLE `user_manager` LIKE `user_guest`;
CREATE TABLE `user_owner` LIKE `user_guest`;
CREATE TABLE `user_id_sequence` (
  `user_id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Temporary import table; rows are distributed to their role tables at the end of this dump.
CREATE TABLE `users` (
  `user_id` int(11) NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(120) NOT NULL,
  `phone` varchar(30) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('guest','front_desk','manager','owner') NOT NULL DEFAULT 'guest',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `staff_pass_vault` text DEFAULT NULL,
  `birthday` date DEFAULT NULL,
  `id_front_path` varchar(255) DEFAULT NULL,
  `id_back_path` varchar(255) DEFAULT NULL,
  `id_verified_at` datetime DEFAULT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `middle_initial` varchar(20) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `suffix` varchar(20) DEFAULT NULL,
  `password_vault` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`, `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`, `last_name`, `suffix`, `password_vault`) VALUES
(1, 'Bella Vista Owner', 'owner@bellavista.com', '09170000001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'owner', '2026-11-19 16:16:30', 'ysTj9IwMET7g0yOFqkZV8XeYRy1A+l2HnDgV43uMeWA=', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(18, 'Jiper', 'manager@bellavista.com', '09312123231', '$2y$10$I9j5BdLYGfOEGdPmUjP14OTLbAISvppugAJvTpdTyPIbO4Bi.oXky', 'manager', '2026-11-25 06:12:04', 'XKCOCu3rjMSV/Obh0/lvQhWawZXxjZrumLWnhtQyfWo=', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(19, 'Ramil', 'staff@bellavista.com', '09231232312', '$2y$10$ZHZbKpdAMdQkFDOIN1.E1uctNC9YrcwLo54j/vSaJUJdGsHPS47iO', 'front_desk', '2026-11-25 06:12:26', 'bAr+1QJtnIY5gB+s1/P7iYHnHLuovY/1XK+B91mmwhA=', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(26, 'Ramil B. Inzon Jr.', 'ramilinzon2006@gmail.com', '09084188037', '$2y$12$0CPv4oO8zrv0f4uVOsMqquonC/DBluXTz4nIIbATP.wlLRM9t.q3S', 'guest', '2026-12-01 07:28:51', NULL, '2006-03-31', 'uploads/guest_ids/id_front_1796110131_7ab97749.jpg', 'uploads/guest_ids/id_back_1796110131_7fbecc0c.jpg', '2026-12-01 15:28:51', 'Ramil', 'B', 'Inzon', 'Jr.', 'Oktm5N+B1suaCJRgJ4fRZhTxmWU8Tq4n14RSIb2Vjv4='),
(27, 'Ramil B. Inzon Jr.', 'ramilinzon@gmail.com', '09757195948', '$2y$12$NCdEtql3xQLgcf9n1xRfKOTmk.espMn.WSxQoIahL9zmSN5HNb/iu', 'guest', '2026-12-02 04:17:34', NULL, '2006-03-31', 'uploads/guest_ids/id_front_1796185054_74dba0ba.jpg', 'uploads/guest_ids/id_back_1796185054_1c92577d.jpg', '2026-12-02 12:17:34', 'Ramil', 'B', 'Inzon', 'Jr.', 'FmMv/TGfOffOfa0ARWX+B30e9aUVf3y7/1av0IO6Ews=');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `activity_logs`
--
ALTER TABLE `activity_logs`
  ADD PRIMARY KEY (`log_id`);

--
-- Indexes for table `bookings`
--
ALTER TABLE `bookings`
  ADD PRIMARY KEY (`booking_id`),
  ADD UNIQUE KEY `booking_ref` (`booking_ref`),
  ADD KEY `room_id` (`room_id`);

--
-- Indexes for table `guest_messages`
--
ALTER TABLE `guest_messages`
  ADD PRIMARY KEY (`message_id`);

--
-- Indexes for table `major_repair_requests`
--
ALTER TABLE `major_repair_requests`
  ADD PRIMARY KEY (`repair_id`);

--
-- Indexes for table `owner_manager_messages`
--
ALTER TABLE `owner_manager_messages`
  ADD PRIMARY KEY (`msg_id`);

--
-- Indexes for table `password_resets`
--
ALTER TABLE `password_resets`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_email` (`email`),
  ADD KEY `idx_expires` (`expires_at`);

--
-- Indexes for table `payment_settings`
--
ALTER TABLE `payment_settings`
  ADD PRIMARY KEY (`setting_id`);

--
-- Indexes for table `rooms`
--
ALTER TABLE `rooms`
  ADD PRIMARY KEY (`room_id`);

--
-- Indexes for table `room_reviews`
--
ALTER TABLE `room_reviews`
  ADD PRIMARY KEY (`review_id`),
  ADD KEY `idx_room_category` (`room_category`),
  ADD KEY `idx_guest_email` (`guest_email`);

--
-- Indexes for table `room_waitlist`
--
ALTER TABLE `room_waitlist`
  ADD PRIMARY KEY (`waitlist_id`),
  ADD KEY `idx_room_dates` (`room_id`,`check_in`,`check_out`,`status`);

--
-- Indexes for table `staff_notifications`
--
ALTER TABLE `staff_notifications`
  ADD PRIMARY KEY (`notif_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `activity_logs`
--
ALTER TABLE `activity_logs`
  MODIFY `log_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=28;

--
-- AUTO_INCREMENT for table `bookings`
--
ALTER TABLE `bookings`
  MODIFY `booking_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `guest_messages`
--
ALTER TABLE `guest_messages`
  MODIFY `message_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `major_repair_requests`
--
ALTER TABLE `major_repair_requests`
  MODIFY `repair_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `owner_manager_messages`
--
ALTER TABLE `owner_manager_messages`
  MODIFY `msg_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `password_resets`
--
ALTER TABLE `password_resets`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rooms`
--
ALTER TABLE `rooms`
  MODIFY `room_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `room_reviews`
--
ALTER TABLE `room_reviews`
  MODIFY `review_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `room_waitlist`
--
ALTER TABLE `room_waitlist`
  MODIFY `waitlist_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `staff_notifications`
--
ALTER TABLE `staff_notifications`
  MODIFY `notif_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=28;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `bookings`
--
ALTER TABLE `bookings`
  ADD CONSTRAINT `bookings_ibfk_1` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`room_id`);

INSERT INTO `user_guest`
  (`user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
   `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
   `last_name`, `suffix`, `password_vault`)
SELECT `user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
       `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
       `last_name`, `suffix`, `password_vault`
FROM `users` WHERE `role` = 'guest';

INSERT INTO `user_staff`
  (`user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
   `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
   `last_name`, `suffix`, `password_vault`)
SELECT `user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
       `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
       `last_name`, `suffix`, `password_vault`
FROM `users` WHERE `role` = 'front_desk';

INSERT INTO `user_manager`
  (`user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
   `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
   `last_name`, `suffix`, `password_vault`)
SELECT `user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
       `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
       `last_name`, `suffix`, `password_vault`
FROM `users` WHERE `role` = 'manager';

INSERT INTO `user_owner`
  (`user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
   `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
   `last_name`, `suffix`, `password_vault`)
SELECT `user_id`, `full_name`, `email`, `phone`, `password`, `role`, `created_at`, `staff_pass_vault`,
       `birthday`, `id_front_path`, `id_back_path`, `id_verified_at`, `first_name`, `middle_initial`,
       `last_name`, `suffix`, `password_vault`
FROM `users` WHERE `role` = 'owner';

INSERT INTO `user_id_sequence` (`user_id`, `email`) SELECT `user_id`, `email` FROM `users`;
DROP TABLE `users`;

CREATE VIEW `users` AS
SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
       last_name, suffix, password_vault, password_hash, status FROM user_guest
UNION ALL
SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
       last_name, suffix, password_vault, password_hash, status FROM user_staff
UNION ALL
SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
       last_name, suffix, password_vault, password_hash, status FROM user_manager
UNION ALL
SELECT user_id, full_name, email, phone, password, role, created_at, staff_pass_vault,
       birthday, id_front_path, id_back_path, id_verified_at, first_name, middle_initial,
       last_name, suffix, password_vault, password_hash, status FROM user_owner;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
