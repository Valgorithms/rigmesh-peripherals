#ifndef RIGMESH_HID_COMMON_H
#define RIGMESH_HID_COMMON_H

#include <stdint.h>
#include <stdio.h>
#include <string.h>

#define RM_MAX_HELD_KEYS 256
#define RM_MAX_MOUSE_BTNS 8
#define RM_MAX_GAMEPADS 4

typedef struct rm_hid_state {
    uint8_t keys[RM_MAX_HELD_KEYS];
    uint8_t mouse_btns[RM_MAX_MOUSE_BTNS];
    uint8_t gamepads[RM_MAX_GAMEPADS];
    int dry_run;
    int self_test;
    int noack;
} rm_hid_state_t;

static inline void rm_state_init(rm_hid_state_t *st, int dry_run, int self_test) {
    memset(st, 0, sizeof(*st));
    st->dry_run = dry_run;
    st->self_test = self_test;
}

/* Returns Linux evdev key code (KEY_*) or 0 if unmapped. */
static inline uint16_t rm_hid_to_linux_evdev(uint16_t hid) {
    switch (hid) {
        case 0x04: return 30;  /* A */
        case 0x05: return 48;  /* B */
        case 0x06: return 46;  /* C */
        case 0x07: return 32;  /* D */
        case 0x08: return 18;  /* E */
        case 0x09: return 33;  /* F */
        case 0x0A: return 34;  /* G */
        case 0x0B: return 35;  /* H */
        case 0x0C: return 23;  /* I */
        case 0x0D: return 36;  /* J */
        case 0x0E: return 37;  /* K */
        case 0x0F: return 38;  /* L */
        case 0x10: return 50;  /* M */
        case 0x11: return 49;  /* N */
        case 0x12: return 24;  /* O */
        case 0x13: return 25;  /* P */
        case 0x14: return 16;  /* Q */
        case 0x15: return 19;  /* R */
        case 0x16: return 31;  /* S */
        case 0x17: return 20;  /* T */
        case 0x18: return 22;  /* U */
        case 0x19: return 47;  /* V */
        case 0x1A: return 17;  /* W */
        case 0x1B: return 45;  /* X */
        case 0x1C: return 21;  /* Y */
        case 0x1D: return 44;  /* Z */
        case 0x1E: return 2;   /* 1 */
        case 0x1F: return 3;   /* 2 */
        case 0x20: return 4;   /* 3 */
        case 0x21: return 5;   /* 4 */
        case 0x22: return 6;   /* 5 */
        case 0x23: return 7;   /* 6 */
        case 0x24: return 8;   /* 7 */
        case 0x25: return 9;   /* 8 */
        case 0x26: return 10;  /* 9 */
        case 0x27: return 11;  /* 0 */
        case 0x28: return 28;  /* Enter */
        case 0x29: return 1;   /* Esc */
        case 0x2A: return 14;  /* Backspace */
        case 0x2B: return 15;  /* Tab */
        case 0x2C: return 57;  /* Space */
        case 0x2D: return 12;  /* Minus */
        case 0x2E: return 13;  /* Equal */
        case 0x2F: return 26;  /* BracketLeft */
        case 0x30: return 27;  /* BracketRight */
        case 0x31: return 43;  /* Backslash */
        case 0x33: return 39;  /* Semicolon */
        case 0x34: return 40;  /* Quote */
        case 0x35: return 41;  /* Backquote */
        case 0x36: return 51;  /* Comma */
        case 0x37: return 52;  /* Period */
        case 0x38: return 53;  /* Slash */
        case 0x39: return 58;  /* CapsLock */
        case 0x3A: return 59;  /* F1 */
        case 0x3B: return 60;  /* F2 */
        case 0x3C: return 61;  /* F3 */
        case 0x3D: return 62;  /* F4 */
        case 0x3E: return 63;  /* F5 */
        case 0x3F: return 64;  /* F6 */
        case 0x40: return 65;  /* F7 */
        case 0x41: return 66;  /* F8 */
        case 0x42: return 67;  /* F9 */
        case 0x43: return 68;  /* F10 */
        case 0x44: return 87;  /* F11 */
        case 0x45: return 88;  /* F12 */
        case 0x46: return 99;  /* PrintScreen */
        case 0x47: return 70;  /* ScrollLock */
        case 0x49: return 110; /* Insert */
        case 0x4A: return 102; /* Home */
        case 0x4B: return 104; /* PageUp */
        case 0x4C: return 111; /* Delete */
        case 0x4D: return 107; /* End */
        case 0x4E: return 109; /* PageDown */
        case 0x4F: return 106; /* Right */
        case 0x50: return 105; /* Left */
        case 0x51: return 108; /* Down */
        case 0x52: return 103; /* Up */
        case 0x53: return 69;  /* NumLock */
        case 0x54: return 98;  /* NumpadDivide */
        case 0x55: return 55;  /* NumpadMultiply */
        case 0x56: return 74;  /* NumpadSubtract */
        case 0x57: return 78;  /* NumpadAdd */
        case 0x58: return 96;  /* NumpadEnter */
        case 0x59: return 79;  /* Numpad1 */
        case 0x5A: return 80;  /* Numpad2 */
        case 0x5B: return 81;  /* Numpad3 */
        case 0x5C: return 75;  /* Numpad4 */
        case 0x5D: return 76;  /* Numpad5 */
        case 0x5E: return 77;  /* Numpad6 */
        case 0x5F: return 71;  /* Numpad7 */
        case 0x60: return 72;  /* Numpad8 */
        case 0x61: return 73;  /* Numpad9 */
        case 0x62: return 82;  /* Numpad0 */
        case 0x63: return 83;  /* NumpadDecimal */
        case 0x65: return 127; /* ContextMenu */
        case 0xE0: return 29;  /* LCtrl */
        case 0xE1: return 42;  /* LShift */
        case 0xE2: return 56;  /* LAlt */
        case 0xE3: return 125; /* MetaLeft */
        case 0xE4: return 97;  /* RCtrl */
        case 0xE5: return 54;  /* RShift */
        case 0xE6: return 100; /* RAlt */
        case 0xE7: return 126; /* MetaRight */
        default: return 0;
    }
}

/* Returns Windows Set-1 scancode (extended keys marked with 0xE000 prefix) or 0 if unmapped. */
static inline uint16_t rm_hid_to_win_scancode(uint16_t hid) {
    switch (hid) {
        case 0x04: return 0x1E;   /* A */
        case 0x05: return 0x30;   /* B */
        case 0x06: return 0x2E;   /* C */
        case 0x07: return 0x20;   /* D */
        case 0x08: return 0x12;   /* E */
        case 0x09: return 0x21;   /* F */
        case 0x0A: return 0x22;   /* G */
        case 0x0B: return 0x23;   /* H */
        case 0x0C: return 0x17;   /* I */
        case 0x0D: return 0x24;   /* J */
        case 0x0E: return 0x25;   /* K */
        case 0x0F: return 0x26;   /* L */
        case 0x10: return 0x32;   /* M */
        case 0x11: return 0x31;   /* N */
        case 0x12: return 0x18;   /* O */
        case 0x13: return 0x19;   /* P */
        case 0x14: return 0x10;   /* Q */
        case 0x15: return 0x13;   /* R */
        case 0x16: return 0x1F;   /* S */
        case 0x17: return 0x14;   /* T */
        case 0x18: return 0x16;   /* U */
        case 0x19: return 0x2F;   /* V */
        case 0x1A: return 0x11;   /* W */
        case 0x1B: return 0x2D;   /* X */
        case 0x1C: return 0x15;   /* Y */
        case 0x1D: return 0x2C;   /* Z */
        case 0x1E: return 0x02;   /* 1 */
        case 0x1F: return 0x03;   /* 2 */
        case 0x20: return 0x04;   /* 3 */
        case 0x21: return 0x05;   /* 4 */
        case 0x22: return 0x06;   /* 5 */
        case 0x23: return 0x07;   /* 6 */
        case 0x24: return 0x08;   /* 7 */
        case 0x25: return 0x09;   /* 8 */
        case 0x26: return 0x0A;   /* 9 */
        case 0x27: return 0x0B;   /* 0 */
        case 0x28: return 0x1C;   /* Enter */
        case 0x29: return 0x01;   /* Esc */
        case 0x2A: return 0x0E;   /* Backspace */
        case 0x2B: return 0x0F;   /* Tab */
        case 0x2C: return 0x39;   /* Space */
        case 0x2D: return 0x0C;   /* Minus */
        case 0x2E: return 0x0D;   /* Equal */
        case 0x2F: return 0x1A;   /* BracketLeft */
        case 0x30: return 0x1B;   /* BracketRight */
        case 0x31: return 0x2B;   /* Backslash */
        case 0x33: return 0x27;   /* Semicolon */
        case 0x34: return 0x28;   /* Quote */
        case 0x35: return 0x29;   /* Backquote */
        case 0x36: return 0x33;   /* Comma */
        case 0x37: return 0x34;   /* Period */
        case 0x38: return 0x35;   /* Slash */
        case 0x39: return 0x3A;   /* CapsLock */
        case 0x3A: return 0x3B;   /* F1 */
        case 0x3B: return 0x3C;   /* F2 */
        case 0x3C: return 0x3D;   /* F3 */
        case 0x3D: return 0x3E;   /* F4 */
        case 0x3E: return 0x3F;   /* F5 */
        case 0x3F: return 0x40;   /* F6 */
        case 0x40: return 0x41;   /* F7 */
        case 0x41: return 0x42;   /* F8 */
        case 0x42: return 0x43;   /* F9 */
        case 0x43: return 0x44;   /* F10 */
        case 0x44: return 0x57;   /* F11 */
        case 0x45: return 0x58;   /* F12 */
        case 0x46: return 0xE037; /* PrintScreen */
        case 0x47: return 0x46;   /* ScrollLock */
        case 0x49: return 0xE052; /* Insert */
        case 0x4A: return 0xE047; /* Home */
        case 0x4B: return 0xE049; /* PageUp */
        case 0x4C: return 0xE053; /* Delete */
        case 0x4D: return 0xE04F; /* End */
        case 0x4E: return 0xE051; /* PageDown */
        case 0x4F: return 0xE04D; /* Right */
        case 0x50: return 0xE04B; /* Left */
        case 0x51: return 0xE050; /* Down */
        case 0x52: return 0xE048; /* Up */
        case 0x53: return 0x45;   /* NumLock */
        case 0x54: return 0xE035; /* NumpadDivide */
        case 0x55: return 0x37;   /* NumpadMultiply */
        case 0x56: return 0x4A;   /* NumpadSubtract */
        case 0x57: return 0x4E;   /* NumpadAdd */
        case 0x58: return 0xE01C; /* NumpadEnter */
        case 0x59: return 0x4F;   /* Numpad1 */
        case 0x5A: return 0x50;   /* Numpad2 */
        case 0x5B: return 0x51;   /* Numpad3 */
        case 0x5C: return 0x4B;   /* Numpad4 */
        case 0x5D: return 0x4C;   /* Numpad5 */
        case 0x5E: return 0x4D;   /* Numpad6 */
        case 0x5F: return 0x47;   /* Numpad7 */
        case 0x60: return 0x48;   /* Numpad8 */
        case 0x61: return 0x49;   /* Numpad9 */
        case 0x62: return 0x52;   /* Numpad0 */
        case 0x63: return 0x53;   /* NumpadDecimal */
        case 0x65: return 0xE05D; /* ContextMenu */
        case 0xE0: return 0x1D;   /* LCtrl */
        case 0xE1: return 0x2A;   /* LShift */
        case 0xE2: return 0x38;   /* LAlt */
        case 0xE3: return 0xE05B; /* MetaLeft */
        case 0xE4: return 0xE01D; /* RCtrl */
        case 0xE5: return 0x36;   /* RShift */
        case 0xE6: return 0xE038; /* RAlt */
        case 0xE7: return 0xE05C; /* MetaRight */
        default: return 0;
    }
}

static inline int rm_held_key_count(const rm_hid_state_t *st) {
    int count = 0;
    int i;
    for (i = 0; i < RM_MAX_HELD_KEYS; i++) {
        if (st->keys[i]) {
            count++;
        }
    }
    return count;
}

static inline int rm_held_btn_count(const rm_hid_state_t *st) {
    int count = 0;
    int i;
    for (i = 0; i < RM_MAX_MOUSE_BTNS; i++) {
        if (st->mouse_btns[i]) {
            count++;
        }
    }
    return count;
}

static inline void rm_strip_newline(char *buf) {
    size_t n = strlen(buf);
    while (n > 0 && (buf[n - 1] == '\n' || buf[n - 1] == '\r')) {
        buf[--n] = '\0';
    }
}

#endif
