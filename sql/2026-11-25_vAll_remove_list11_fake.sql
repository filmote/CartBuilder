-- Recreates vAll from the live definition (2026-11-25) with:
--   * the UNION ALL that faked ListID 11 from ListID 7's rows removed
--   * the .arduboy handling: when Titles.ArduboyFile is set, Hex is that path and Data / Save are blank
-- The Seq column and the CategoryID, Seq ordering are kept as they were.
--
-- Run it once Titles.ArduboyFile exists (sql/2026-11-23_add_ArduboyFile.sql, already run).
-- CREATE OR REPLACE swaps the view in one step, so it is never missing if something fails.

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vAll` AS
SELECT
  `ca`.`ListID` AS `ListID`,
  `ca`.`CategoryID` AS `CategoryID`,
  CASE WHEN `ti`.`ID` IS NOT NULL THEN `ti`.`Title` ELSE `ct`.`Description` END AS `Title`,
  CASE WHEN `ti`.`ID` IS NOT NULL
       THEN CASE WHEN coalesce(`ca`.`AltImage`,'') <> '' THEN `ca`.`AltImage` ELSE `bu`.`Image` END
       ELSE `ct`.`Image` END AS `Image`,
  CASE WHEN coalesce(`ti`.`ArduboyFile`,'') <> '' THEN `ti`.`ArduboyFile` ELSE coalesce(`bu`.`Hex`,'')  END AS `Hex`,
  CASE WHEN coalesce(`ti`.`ArduboyFile`,'') <> '' THEN ''                 ELSE coalesce(`bu`.`Data`,'') END AS `Data`,
  CASE WHEN coalesce(`ti`.`ArduboyFile`,'') <> '' THEN ''                 ELSE coalesce(`bu`.`Save`,'') END AS `Save`,
  coalesce(`ti`.`Version`,'') AS `Version`,
  coalesce(`ti`.`Developer`,'') AS `Developer`,
  coalesce(`ti`.`Description`,'') AS `Description`,
  `ti`.`Likes` AS `Likes`,
  coalesce(`ti`.`Website`,'') AS `Website`,
  coalesce(`ti`.`Source`,'') AS `Source`,
  coalesce(`ti`.`EEPROM_Start`,'') AS `EEPROM_Start`,
  coalesce(`ti`.`EEPROM_End`,'') AS `EEPROM_End`,
  coalesce(`ti`.`EEPROM_Hash`,'') AS `EEPROM_Hash`,
  `ti`.`Size` AS `Size`,
  `ca`.`Seq` AS `Seq`
FROM ((((`List_Details` `ca`
  JOIN `Lists` `li` ON (`ca`.`ListID` = `li`.`ID`))
  LEFT JOIN `Categories` `ct` ON (`ct`.`ID` = `ca`.`CategoryID` AND `ct`.`ListID` = `ca`.`ListID`))
  LEFT JOIN `Titles` `ti` ON (`ca`.`TitleID` = `ti`.`ID`))
  LEFT JOIN `Builds` `bu` ON (`ti`.`ID` = `bu`.`ID` AND `li`.`PlatformID` = `bu`.`PlatformID`))
ORDER BY `ca`.`CategoryID` ASC, `ca`.`Seq` ASC;
