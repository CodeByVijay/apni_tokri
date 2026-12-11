-- Allow ingredient lineup rows without costing quantities (configuration in progress).
-- Existing rows keep their values; calculator still requires positive qty to cost.

ALTER TABLE `product_ingredients`
    MODIFY `qty` DECIMAL(12,3) NULL DEFAULT NULL,
    MODIFY `qty_unit` VARCHAR(16) NULL DEFAULT NULL;