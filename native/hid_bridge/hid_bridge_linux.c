#include "hid_common.h"

#include <errno.h>
#include <fcntl.h>
#include <linux/uinput.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

static int emit_ev(int fd, uint16_t type, uint16_t code, int32_t value) {
    struct input_event ie;
    memset(&ie, 0, sizeof(ie));
    ie.type = type;
    ie.code = code;
    ie.value = value;
    if (write(fd, &ie, sizeof(ie)) != (ssize_t) sizeof(ie)) {
        return -1;
    }
    return 0;
}

static void emit_syn(int fd) {
    if (fd >= 0) {
        (void) emit_ev(fd, EV_SYN, SYN_REPORT, 0);
    }
}

static int setup_uinput_device(void) {
    int fd = open("/dev/uinput", O_WRONLY | O_NONBLOCK);
    if (fd < 0) {
        return -1;
    }
    (void) ioctl(fd, UI_SET_EVBIT, EV_KEY);
    (void) ioctl(fd, UI_SET_EVBIT, EV_REL);
    (void) ioctl(fd, UI_SET_RELBIT, REL_X);
    (void) ioctl(fd, UI_SET_RELBIT, REL_Y);
    (void) ioctl(fd, UI_SET_RELBIT, REL_WHEEL);
    (void) ioctl(fd, UI_SET_RELBIT, REL_HWHEEL);
    (void) ioctl(fd, UI_SET_EVBIT, EV_ABS);
    (void) ioctl(fd, UI_SET_ABSBIT, ABS_X);
    (void) ioctl(fd, UI_SET_ABSBIT, ABS_Y);

    struct uinput_abs_setup abs_setup;
    memset(&abs_setup, 0, sizeof(abs_setup));
    abs_setup.code = ABS_X;
    abs_setup.absinfo.minimum = 0;
    abs_setup.absinfo.maximum = 65535;
    (void) ioctl(fd, UI_ABS_SETUP, &abs_setup);
    abs_setup.code = ABS_Y;
    (void) ioctl(fd, UI_ABS_SETUP, &abs_setup);

    (void) ioctl(fd, UI_SET_KEYBIT, BTN_LEFT);
    (void) ioctl(fd, UI_SET_KEYBIT, BTN_RIGHT);
    (void) ioctl(fd, UI_SET_KEYBIT, BTN_MIDDLE);

    for (uint16_t hid = 0x04; hid <= 0xE7; hid++) {
        uint16_t code = rm_hid_to_linux_evdev(hid);
        if (code != 0) {
            (void) ioctl(fd, UI_SET_KEYBIT, code);
        }
    }

    struct uinput_setup usetup;
    memset(&usetup, 0, sizeof(usetup));
    usetup.id.bustype = BUS_USB;
    usetup.id.vendor = 0x1209;
    usetup.id.product = 0x524D;
    strncpy(usetup.name, "Rigmesh Virtual HID", UINPUT_MAX_NAME_SIZE - 1);

    if (ioctl(fd, UI_DEV_SETUP, &usetup) < 0 || ioctl(fd, UI_DEV_CREATE) < 0) {
        close(fd);
        return -1;
    }
    return fd;
}

static uint16_t mouse_btn_to_evdev(int btn) {
    switch (btn) {
        case 0: return BTN_LEFT;
        case 1: return BTN_RIGHT;
        case 2: return BTN_MIDDLE;
        default: return BTN_LEFT;
    }
}

static int release_all_inputs(rm_hid_state_t *st, int fd) {
    int released = 0;
    for (int hid = 0; hid < RM_MAX_HELD_KEYS; hid++) {
        if (st->keys[hid]) {
            st->keys[hid] = 0;
            released++;
            if (fd >= 0) {
                uint16_t code = rm_hid_to_linux_evdev((uint16_t) hid);
                if (code != 0) {
                    (void) emit_ev(fd, EV_KEY, code, 0);
                }
            }
        }
    }
    for (int b = 0; b < RM_MAX_MOUSE_BTNS; b++) {
        if (st->mouse_btns[b]) {
            st->mouse_btns[b] = 0;
            released++;
            if (fd >= 0) {
                (void) emit_ev(fd, EV_KEY, mouse_btn_to_evdev(b), 0);
            }
        }
    }
    for (int s = 0; s < RM_MAX_GAMEPADS; s++) {
        if (st->gamepads[s]) {
            st->gamepads[s] = 0;
            released++;
        }
    }
    emit_syn(fd);
    return released;
}

static int run_self_test(void) {
    rm_hid_state_t st;
    rm_state_init(&st, 1, 1);

    if (rm_hid_to_linux_evdev(0x04) != 30
        || rm_hid_to_linux_evdev(0x2D) != 12
        || rm_hid_to_linux_evdev(0x3A) != 59
        || rm_hid_to_linux_evdev(0x47) != 70
        || rm_hid_to_linux_evdev(0x4C) != 111
        || rm_hid_to_linux_evdev(0xE3) != 125) {
        fprintf(stderr, "SELF_TEST_FAIL evdev mapping mismatch\n");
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
    int released = release_all_inputs(&st, -1);
    if (released != 4 || rm_held_key_count(&st) != 0 || rm_held_btn_count(&st) != 0) {
        fprintf(stderr, "SELF_TEST_FAIL release_all expected 4 got %d\n", released);
        return 1;
    }
    printf("SELF_TEST_OK backend=linux-uinput-dry-run released=%d\n", released);
    return 0;
}

static int parse_one_uint(const char *s, unsigned int *out) {
    char *end = NULL;
    if (*s == '\0') return 0;
    unsigned long v = strtoul(s, &end, 10);
    if (end == s || *end != '\0') return 0;
    *out = (unsigned int) v;
    return 1;
}

static int parse_two_ints(const char *s, int *a, int *b) {
    char *end1 = NULL;
    char *end2 = NULL;
    if (*s == '\0') return 0;
    long v1 = strtol(s, &end1, 10);
    if (end1 == s || (*end1 != ' ' && *end1 != '\t')) return 0;
    long v2 = strtol(end1, &end2, 10);
    if (end2 == end1 || *end2 != '\0') return 0;
    *a = (int) v1;
    *b = (int) v2;
    return 1;
}

int main(int argc, char **argv) {
    int dry_run = 0;
    int self_test = 0;
    for (int i = 1; i < argc; i++) {
        if (strcmp(argv[i], "--dry-run") == 0) {
            dry_run = 1;
        } else if (strcmp(argv[i], "--self-test") == 0) {
            self_test = 1;
        }
    }
    if (self_test) {
        return run_self_test();
    }

    rm_hid_state_t st;
    rm_state_init(&st, dry_run, 0);
    int fd = -1;
    if (!dry_run) {
        fd = setup_uinput_device();
        if (fd < 0) {
            fprintf(stderr, "Unable to open /dev/uinput: %s\n", strerror(errno));
            return 2;
        }
    }

    (void) setvbuf(stdin, NULL, _IOFBF, 4096);
    printf("READY linux-uinput%s\n", dry_run ? "-dry-run" : "");
    fflush(stdout);

    char line[256];
    while (fgets(line, sizeof(line), stdin) != NULL) {
        rm_strip_newline(line);
        unsigned int code = 0;
        int a = 0, b = 0, slot = 0, buttons = 0;
        int ax0 = 0, ax1 = 0, ax2 = 0, ax3 = 0, ax4 = 0, ax5 = 0;

        if (strncmp(line, "MOVE_ABS ", 9) == 0 && parse_two_ints(line + 9, &a, &b)) {
            if (a < 0) a = 0;
            if (a > 65535) a = 65535;
            if (b < 0) b = 0;
            if (b > 65535) b = 65535;
            if (fd >= 0) {
                (void) emit_ev(fd, EV_ABS, ABS_X, a);
                (void) emit_ev(fd, EV_ABS, ABS_Y, b);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK MOVE_ABS x=%d y=%d\n", a, b);
                fflush(stdout);
            }
        } else if (strncmp(line, "MOVE_REL ", 9) == 0 && parse_two_ints(line + 9, &a, &b)) {
            if (fd >= 0) {
                (void) emit_ev(fd, EV_REL, REL_X, a);
                (void) emit_ev(fd, EV_REL, REL_Y, b);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK MOVE_REL dx=%d dy=%d\n", a, b);
                fflush(stdout);
            }
        } else if (strncmp(line, "BTN_DOWN ", 9) == 0 && parse_one_uint(line + 9, &code) && code < RM_MAX_MOUSE_BTNS) {
            st.mouse_btns[code] = 1;
            if (fd >= 0) {
                (void) emit_ev(fd, EV_KEY, mouse_btn_to_evdev((int) code), 1);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK BTN_DOWN btn=%u\n", code);
                fflush(stdout);
            }
        } else if (strncmp(line, "BTN_UP ", 7) == 0 && parse_one_uint(line + 7, &code) && code < RM_MAX_MOUSE_BTNS) {
            st.mouse_btns[code] = 0;
            if (fd >= 0) {
                (void) emit_ev(fd, EV_KEY, mouse_btn_to_evdev((int) code), 0);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK BTN_UP btn=%u\n", code);
                fflush(stdout);
            }
        } else if (strncmp(line, "KEY_DOWN ", 9) == 0 && parse_one_uint(line + 9, &code) && code < RM_MAX_HELD_KEYS) {
            uint16_t ev = rm_hid_to_linux_evdev((uint16_t) code);
            st.keys[code] = 1;
            if (fd >= 0 && ev != 0) {
                (void) emit_ev(fd, EV_KEY, ev, 1);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK KEY_DOWN hid=%u evdev=%u\n", code, (unsigned int) ev);
                fflush(stdout);
            }
        } else if (strncmp(line, "KEY_UP ", 7) == 0 && parse_one_uint(line + 7, &code) && code < RM_MAX_HELD_KEYS) {
            uint16_t ev = rm_hid_to_linux_evdev((uint16_t) code);
            st.keys[code] = 0;
            if (fd >= 0 && ev != 0) {
                (void) emit_ev(fd, EV_KEY, ev, 0);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK KEY_UP hid=%u evdev=%u\n", code, (unsigned int) ev);
                fflush(stdout);
            }
        } else if (strncmp(line, "WHEEL ", 6) == 0 && parse_two_ints(line + 6, &a, &b)) {
            if (fd >= 0) {
                (void) emit_ev(fd, EV_REL, REL_HWHEEL, a);
                (void) emit_ev(fd, EV_REL, REL_WHEEL, b);
                emit_syn(fd);
            }
            if (!st.noack) {
                printf("OK WHEEL wx=%d wy=%d\n", a, b);
                fflush(stdout);
            }
        } else if (strncmp(line, "GAMEPAD ", 8) == 0 && sscanf(line + 8, "%d %d %d %d %d %d %d %d", &slot, &buttons, &ax0, &ax1, &ax2, &ax3, &ax4, &ax5) == 8 && slot >= 0 && slot < RM_MAX_GAMEPADS) {
            st.gamepads[slot] = (buttons != 0 || ax0 != 0 || ax1 != 0 || ax2 != 0 || ax3 != 0 || ax4 != 0 || ax5 != 0) ? 1 : 0;
            if (!st.noack) {
                printf("OK GAMEPAD slot=%d buttons=%d\n", slot, buttons);
                fflush(stdout);
            }
        } else if (strcmp(line, "RELEASE_ALL") == 0) {
            int rel = release_all_inputs(&st, fd);
            printf("OK RELEASE_ALL released=%d\n", rel);
            fflush(stdout);
        } else if (strncmp(line, "NOACK ", 6) == 0 && parse_one_uint(line + 6, &code)) {
            st.noack = code ? 1 : 0;
            printf("OK NOACK=%d\n", st.noack);
            fflush(stdout);
        } else if (strcmp(line, "QUIT") == 0) {
            int rel = release_all_inputs(&st, fd);
            printf("OK QUIT released=%d\n", rel);
            fflush(stdout);
            break;
        } else {
            if (!st.noack) {
                printf("ERR unknown_command\n");
                fflush(stdout);
            }
        }
    }

    (void) release_all_inputs(&st, fd);
    if (fd >= 0) {
        (void) ioctl(fd, UI_DEV_DESTROY);
        close(fd);
    }
    return 0;
}
