# Date picker

Every date field uses Flatpickr. The calendar is seven fixed columns: the weekday header and the day grid (`.flatpickr-weekdaycontainer`, `.dayContainer`) both use `grid-template-columns: repeat(7, minmax(0, 1fr))`, so each date sits under its weekday.

Change the size of a day through `.flatpickr-day` width and height. Do not turn the day grid back into a wrapping flex row, because a narrower day lets eight days into one row and shifts every date.
