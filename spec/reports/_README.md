# Report queries

Portable SQL for the reports of spec §10, run unchanged by every port. Parameters are named (`:company`);
a port binds them by name or rewrites them to positional placeholders, as the PHP port does.

Every report counts only `POSTED` and `REVERSED` vouchers. Closing vouchers are excluded from the current year
unless `:include_closing = 1`; closing vouchers of earlier years always count (docs/01 H2), so balance-sheet
accounts open with the retained earnings the earlier close moved.

`:exclude_pairs = 1` hides a voucher and its reversal when both fall inside `:from`–`:to` (spec §10.3 option).

The files in `integrity/` are the checks of spec §10.12. Each must return zero rows; any row is a finding.
