-- Migration 046: Add audio (MP3) media type
-- Allows MP3 files to be stored as media items (type = 'audio')

ALTER TABLE `media` MODIFY COLUMN `type` ENUM('image','video','audio') NOT NULL;
