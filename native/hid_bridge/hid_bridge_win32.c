#include "hid_common.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <windows.h>

static void send_win_key(uint16_t hid, int is_down) {
    uint16_t sc = rm_hid_to_win_scancode(hid);
    if (sc == 0) {
        return;
    }
    INPUT inp;
    memset(&inp, 0, sizeof(inp));
    inp.type = INPUT_KEYBOARD;
    inp.ki.wScan = (WORD) (sc & 0xFF);
    inp.ki.dwFlags = KEYEVENTF_SCANCODE;
    if ((sc & 0xFF00) == 0xE000) {
        inp.ki.dwFlags |= KEYEVENTF_EXTENDEDKEY;
    }
    if (!is_down) {
        inp.ki.dwFlags |= KEYEVENTF_KEYUP;
    }
    (void) SendInput(1, &inp, sizeof(INPUT));
}

static void send_win_mouse_rel(int dx, int dy) {
    INPUT inp;
    memset(&inp, 0, sizeof(inp));
    inp.type = INPUT_MOUSE;
    inp.mi.dx = dx;
    inp.mi.dy = dy;
    inp.mi.dwFlags = MOUSEEVENTF_MOVE;
    (void) SendInput(1, &inp, sizeof(INPUT));
}

static void send_win_mouse_abs(int x, int y) {
    INPUT inp;
    if (x < 0) x = 0;
    if (x > 65535) x = 65535;
    if (y < 0) y = 0;
    if (y > 65535) y = 65535;
    memset(&inp, 0, sizeof(inp));
    inp.type = INPUT_MOUSE;
    inp.mi.dx = x;
    inp.mi.dy = y;
    inp.mi.dwFlags = MOUSEEVENTF_MOVE | MOUSEEVENTF_ABSOLUTE;
    (void) SendInput(1, &inp, sizeof(INPUT));
}

static void send_win_mouse_btn(unsigned int btn, int is_down) {
    INPUT inp;
    memset(&inp, 0, sizeof(inp));
    inp.type = INPUT_MOUSE;
    if (btn == 0) {
        inp.mi.dwFlags = is_down ? MOUSEEVENTF_LEFTDOWN : MOUSEEVENTF_LEFTUP;
    } else if (btn == 1) {
        inp.mi.dwFlags = is_down ? MOUSEEVENTF_RIGHTDOWN : MOUSEEVENTF_RIGHTUP;
    } else {
        inp.mi.dwFlags = is_down ? MOUSEEVENTF_MIDDLEDOWN : MOUSEEVENTF_MIDDLEUP;
    }
    (void) SendInput(1, &inp, sizeof(INPUT));
}

static void send_win_wheel(int wx, int wy) {
    INPUT inp;
    if (wy != 0) {
        memset(&inp, 0, sizeof(inp));
        inp.type = INPUT_MOUSE;
        inp.mi.mouseData = (DWORD) (wy * WHEEL_DELTA);
        inp.mi.dwFlags = MOUSEEVENTF_WHEEL;
        (void) SendInput(1, &inp, sizeof(INPUT));
    }
    if (wx != 0) {
        memset(&inp, 0, sizeof(inp));
        inp.type = INPUT_MOUSE;
        inp.mi.mouseData = (DWORD) (wx * WHEEL_DELTA);
        inp.mi.dwFlags = MOUSEEVENTF_HWHEEL;
        (void) SendInput(1, &inp, sizeof(INPUT));
    }
}

static int release_all_inputs(rm_hid_state_t *st) {
    int released = 0;
    int hid, b, s;
    for (hid = 0; hid < RM_MAX_HELD_KEYS; hid++) {
        if (st->keys[hid]) {
            st->keys[hid] = 0;
            released++;
            if (!st->dry_run) {
                send_win_key((uint16_t) hid, 0);
            }
        }
    }
    for (b = 0; b < RM_MAX_MOUSE_BTNS; b++) {
        if (st->mouse_btns[b]) {
            st->mouse_btns[b] = 0;
            released++;
            if (!st->dry_run) {
                send_win_mouse_btn((unsigned int) b, 0);
            }
        }
    }
    for (s = 0; s < RM_MAX_GAMEPADS; s++) {
        if (st->gamepads[s]) {
            st->gamepads[s] = 0;
            released++;
        }
    }
    return released;
}

static int run_self_test(void) {
    rm_hid_state_t st;
    int released;
    rm_state_init(&st, 1, 1);

    if (rm_hid_to_win_scancode(0x04) != 0x1E
        || rm_hid_to_win_scancode(0x2D) != 0x0C
        || rm_hid_to_win_scancode(0x3A) != 0x3B
        || rm_hid_to_win_scancode(0x47) != 0x46
        || rm_hid_to_win_scancode(0x4C) != 0xE053
        || rm_hid_to_win_scancode(0xE3) != 0xE05B) {
        fprintf(stderr, "SELF_TEST_FAIL win32 scancode mapping mismatch\n");
        return 1;
    }
    if (st.noack != 0) {
        fprintf(stderr, "SELF_TEST_FAIL expected noack=0 default\n");
        return 1;
    }
    st.keys[0x04] = 1;
    st.keys[0xE0] = 1;
    st.mouse_btns[0] = 1;
    st.gamepads[0] = 1;
    released = release_all_inputs(&st);
    if (released != 4 || rm_held_key_count(&st) != 0 || rm_held_btn_count(&st) != 0) {
        fprintf(stderr, "SELF_TEST_FAIL release_all expected 4 got %d\n", released);
        return 1;
    }
    printf("SELF_TEST_OK backend=win32-sendinput-dry-run released=%d\n", released);
    return 0;
}

int main(int argc, char **argv) {
    int dry_run = 0;
    int self_test = 0;
    int i;
    rm_hid_state_t st;
    char line[256];

    for (i = 1; i < argc; i++) {
        if (strcmp(argv[i], "--dry-run") == 0) {
            dry_run = 1;
        } else if (strcmp(argv[i], "--self-test") == 0) {
            self_test = 1;
        }
    }
    if (self_test) {
        return run_self_test();
    }

    rm_state_init(&st, dry_run, 0);
    printf("READY win32-sendinput%s\n", dry_run ? "-dry-run" : "");
    fflush(stdout);

    while (fgets(line, sizeof(line), stdin) != NULL) {
        unsigned int code = 0;
        int a = 0, b = 0, slot = 0, buttons = 0;
        int ax0 = 0, ax1 = 0, ax2 = 0, ax3 = 0, ax4 = 0, ax5 = 0;
        rm_strip_newline(line);

        if (strcmp(line, "QUIT") == 0) {
            int rel = release_all_inputs(&st);
            printf("OK QUIT released=%d\n", rel);
            fflush(stdout);
            break;
        } else if (strcmp(line, "RELEASE_ALL") == 0) {
            int rel = release_all_inputs(&st);
            printf("OK RELEASE_ALL released=%d\n", rel);
            fflush(stdout);
        } else if (sscanf(line, "NOACK %d", &a) == 1) {
            st.noack = a ? 1 : 0;
            printf("OK NOACK=%d\n", st.noack);
            fflush(stdout);
        } else if (sscanf(line, "KEY_DOWN %u", &code) == 1 && code < RM_MAX_HELD_KEYS) {
            uint16_t sc = rm_hid_to_win_scancode((uint16_t) code);
            st.keys[code] = 1;
            if (!dry_run && sc != 0) {
                send_win_key((uint16_t) code, 1);
            }
            if (!st.noack) {
                printf("OK KEY_DOWN hid=%u scancode=%u\n", code, (unsigned int) sc);
                fflush(stdout);
            }
        } else if (sscanf(line, "KEY_UP %u", &code) == 1 && code < RM_MAX_HELD_KEYS) {
            uint16_t sc = rm_hid_to_win_scancode((uint16_t) code);
            st.keys[code] = 0;
            if (!dry_run && sc != 0) {
                send_win_key((uint16_t) code, 0);
            }
            if (!st.noack) {
                printf("OK KEY_UP hid=%u scancode=%u\n", code, (unsigned int) sc);
                fflush(stdout);
            }
        } else if (sscanf(line, "MOVE_REL %d %d", &a, &b) == 2) {
            if (!dry_run) {
                send_win_mouse_rel(a, b);
            }
            if (!st.noack) {
                printf("OK MOVE_REL dx=%d dy=%d\n", a, b);
                fflush(stdout);
            }
        } else if (sscanf(line, "MOVE_ABS %d %d", &a, &b) == 2) {
            if (a < 0) a = 0;
            if (a > 65535) a = 65535;
            if (b < 0) b = 0;
            if (b > 65535) b = 65535;
            if (!dry_run) {
                send_win_mouse_abs(a, b);
            }
            if (!st.noack) {
                printf("OK MOVE_ABS x=%d y=%d\n", a, b);
                fflush(stdout);
            }
        } else if (sscanf(line, "BTN_DOWN %u", &code) == 1 && code < RM_MAX_MOUSE_BTNS) {
            st.mouse_btns[code] = 1;
            if (!dry_run) {
                send_win_mouse_btn(code, 1);
            }
            if (!st.noack) {
                printf("OK BTN_DOWN btn=%u\n", code);
                fflush(stdout);
            }
        } else if (sscanf(line, "BTN_UP %u", &code) == 1 && code < RM_MAX_MOUSE_BTNS) {
            st.mouse_btns[code] = 0;
            if (!dry_run) {
                send_win_mouse_btn(code, 0);
            }
            if (!st.noack) {
                printf("OK BTN_UP btn=%u\n", code);
                fflush(stdout);
            }
        } else if (sscanf(line, "WHEEL %d %d", &a, &b) == 2) {
            if (!dry_run) {
                send_win_wheel(a, b);
            }
            if (!st.noack) {
                printf("OK WHEEL wx=%d wy=%d\n", a, b);
                fflush(stdout);
            }
        } else if (sscanf(line, "GAMEPAD %d %d %d %d %d %d %d %d", &slot, &buttons, &ax0, &ax1, &ax2, &ax3, &ax4, &ax5) == 8 && slot >= 0 && slot < RM_MAX_GAMEPADS) {
            st.gamepads[slot] = (buttons != 0 || ax0 != 0 || ax1 != 0 || ax2 != 0 || ax3 != 0 || ax4 != 0 || ax5 != 0) ? 1 : 0;
            if (!st.noack) {
                printf("OK GAMEPAD slot=%d buttons=%d driver=vigembus-untested\n", slot, buttons);
                fflush(stdout);
            }
        } else {
            if (!st.noack) {
                printf("ERR unknown_command\n");
                fflush(stdout);
            }
        }
    }

    (void) release_all_inputs(&st);
    return 0;
}
