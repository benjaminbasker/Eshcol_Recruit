-- Eshcol Recruit (6 Dec 2026): each client's working hours (Benjamin: AdvantEdge works 10 am to 6.30 pm, but the
-- joining reminder said 9 am, the one reporting time for every client in Settings › WhatsApp). The joining reminder
-- now uses the client's own start time and hours; clients without them keep the time in Settings › WhatsApp.

ALTER TABLE clients
  ADD COLUMN work_start TIME NULL AFTER maps_url,
  ADD COLUMN work_end TIME NULL AFTER work_start
