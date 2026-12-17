- **The status watchdog can watch more than the backup.** Any job can now report
  in to the watchdog, each with its own allowed silence, listed in
  `HEARTBEAT_NAMES` (for example `backup:26h,sync:90m`); one that goes quiet
  past its window alerts by name. With nothing listed it watches the backup on
  the same 26-hour window as before (WHIT-602).
