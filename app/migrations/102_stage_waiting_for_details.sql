-- Plan 2.2 (10 Dec 2026): the first stage is renamed "Waiting for their details", so the backlog explains itself.
-- Only if it still has its original name; a name you chose in Settings is left alone. Rules find stages by code.
UPDATE stages SET name = 'Waiting for their details' WHERE name = 'Applied'
;;
