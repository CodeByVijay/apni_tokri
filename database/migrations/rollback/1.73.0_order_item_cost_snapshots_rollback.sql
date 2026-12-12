-- Rollback 1.73.0: Remove historical order item cost snapshots table.
DROP TABLE IF EXISTS `order_item_cost_snapshots`;
