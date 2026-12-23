"""Characters that a reader does not see, so nothing can be hidden with them."""

import re
import unicodedata

# Unicode's Default_Ignorable_Code_Point, which renderers draw as nothing. Not all of it is in the
# categories below: joiners, fillers and variation selectors are marks or letters.
_IGNORABLE = re.compile(
    "[\u00ad\u034f\u061c\u115f\u1160\u17b4\u17b5\u180b-\u180f\u200b-\u200f\u202a-\u202e"
    "\u2060-\u206f\u3164\ufe00-\ufe0f\ufeff\uffa0\ufff0-\ufff8\U0001bca0-\U0001bca3"
    "\U0001d173-\U0001d17a\U000e0000-\U000e0fff]"
)
_NON_ASCII = re.compile(r"[^\x00-\x7f]")


def drop_invisible(text: str) -> str:
    """The text without ignorable, format and private-use characters."""
    return _NON_ASCII.sub(
        lambda m: "" if unicodedata.category(m[0]) in ("Cf", "Co") else m[0],
        _IGNORABLE.sub("", text),
    )
