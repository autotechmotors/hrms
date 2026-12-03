# Desk test punch

Super Admin only. On one employee's attendance page, Punch IN and Punch OUT sit at the top.

Punch IN records the same attendance punch a successful face scan on the IN terminal records. Punch OUT does that for the OUT terminal. The day stays a machine day. A day already marked Manual is not rewritten.

The popup asks whether the door downstairs should open. Open door sends the terminal's door command and records the punch. Entry only records the punch and leaves the door closed.

Route: `attendance.test-punch`. No other role can open it.
