-- Revert only when no NULL qty rows remain (clean incomplete rows first).

UPDATE `product_ingredients` SET `qty` = 0, `qty_unit` = 'g' WHERE `qty` IS NULL OR `qty_unit` IS NULL OR `qty_unit` = '';

ALTER TABLE `product_ingredients`
    MODIFY `qty` DECIMAL(12,3) NOT NULL,
    MODIFY `qty_unit` VARCHAR(16) NOT NULL;