/*
 * A templomoldal miserend-doboza: egy hét egyszerre, lapozással, szűréssel, ugrással egy napra.
 *
 * Az adat (az idei és a jövő év minden alkalma) az oldallal együtt érkezik, l. ScheduleBox a
 * PHP oldalon, ezért itt nincs letöltés, és nincs mire várni. Amíg ez a fájl nem fut le (vagy
 * hibázik), a szerver listája látszik.
 *
 * Két szabály tartja egyben:
 *  - egy héten belül semmi nem mozdul el: a szűrő csak halványít, és ami kinyílik, az a lap
 *    fölött lebeg;
 *  - minden alkalom külön sorban áll, az időpontja mellett a nevével és a saját részleteivel,
 *    és egy nap csak annyi helyet kap, amennyi ezekhez kell.
 */
(function () {
    'use strict';

    // [szélesség, rajz], a Font Awesome ingyenes készletéből: a lapon használt ikonok, betűkészlet nélkül.
    const IKONOK = {
        'calendar-week': [448,'M128 0c17.7 0 32 14.3 32 32l0 32 128 0 0-32c0-17.7 14.3-32 32-32s32 14.3 32 32l0 32 48 0c26.5 0 48 21.5 48 48l0 48L0 160l0-48C0 85.5 21.5 64 48 64l48 0 0-32c0-17.7 14.3-32 32-32zM0 192l448 0 0 272c0 26.5-21.5 48-48 48L48 512c-26.5 0-48-21.5-48-48L0 192zm80 64c-8.8 0-16 7.2-16 16l0 64c0 8.8 7.2 16 16 16l288 0c8.8 0 16-7.2 16-16l0-64c0-8.8-7.2-16-16-16L80 256z'],
        'church': [640,'M344 24c0-13.3-10.7-24-24-24s-24 10.7-24 24l0 24-32 0c-13.3 0-24 10.7-24 24s10.7 24 24 24l32 0 0 46.4L183.3 210c-14.5 8.7-23.3 24.3-23.3 41.2L160 512l96 0 0-96c0-35.3 28.7-64 64-64s64 28.7 64 64l0 96 96 0 0-260.8c0-16.9-8.8-32.5-23.3-41.2L344 142.4 344 96l32 0c13.3 0 24-10.7 24-24s-10.7-24-24-24l-32 0 0-24zM24.9 330.3C9.5 338.8 0 354.9 0 372.4L0 464c0 26.5 21.5 48 48 48l80 0 0-238.4L24.9 330.3zM592 512c26.5 0 48-21.5 48-48l0-91.6c0-17.5-9.5-33.6-24.9-42.1L512 273.6 512 512l80 0z'],
        'comments': [640,'M208 352c114.9 0 208-78.8 208-176S322.9 0 208 0S0 78.8 0 176c0 38.6 14.7 74.3 39.6 103.4c-3.5 9.4-8.7 17.7-14.2 24.7c-4.8 6.2-9.7 11-13.3 14.3c-1.8 1.6-3.3 2.9-4.3 3.7c-.5 .4-.9 .7-1.1 .8l-.2 .2s0 0 0 0s0 0 0 0C1 327.2-1.4 334.4 .8 340.9S9.1 352 16 352c21.8 0 43.8-5.6 62.1-12.5c9.2-3.5 17.8-7.4 25.2-11.4C134.1 343.3 169.8 352 208 352zM448 176c0 112.3-99.1 196.9-216.5 207C255.8 457.4 336.4 512 432 512c38.2 0 73.9-8.7 104.7-23.9c7.5 4 16 7.9 25.2 11.4c18.3 6.9 40.3 12.5 62.1 12.5c6.9 0 13.1-4.5 15.2-11.1c2.1-6.6-.2-13.8-5.8-17.9c0 0 0 0 0 0s0 0 0 0l-.2-.2c-.2-.2-.6-.4-1.1-.8c-1-.8-2.5-2-4.3-3.7c-3.6-3.3-8.5-8.1-13.3-14.3c-5.5-7-10.7-15.4-14.2-24.7c24.9-29 39.6-64.7 39.6-103.4c0-92.8-84.9-168.9-192.6-175.5c.4 5.1 .6 10.3 .6 15.5z'],
        'hands-praying': [640,'M351.2 4.8c3.2-2 6.6-3.3 10-4.1c4.7-1 9.6-.9 14.1 .1c7.7 1.8 14.8 6.5 19.4 13.6L514.6 194.2c8.8 13.1 13.4 28.6 13.4 44.4l0 73.5c0 6.9 4.4 13 10.9 15.2l79.2 26.4C631.2 358 640 370.2 640 384l0 96c0 9.9-4.6 19.3-12.5 25.4s-18.1 8.1-27.7 5.5L431 465.9c-56-14.9-95-65.7-95-123.7L336 224c0-17.7 14.3-32 32-32s32 14.3 32 32l0 80c0 8.8 7.2 16 16 16s16-7.2 16-16l0-84.9c0-7-1.8-13.8-5.3-19.8L340.3 48.1c-1.7-3-2.9-6.1-3.6-9.3c-1-4.7-1-9.6 .1-14.1c1.9-8 6.8-15.2 14.3-19.9zm-62.4 0c7.5 4.6 12.4 11.9 14.3 19.9c1.1 4.6 1.2 9.4 .1 14.1c-.7 3.2-1.9 6.3-3.6 9.3L213.3 199.3c-3.5 6-5.3 12.9-5.3 19.8l0 84.9c0 8.8 7.2 16 16 16s16-7.2 16-16l0-80c0-17.7 14.3-32 32-32s32 14.3 32 32l0 118.2c0 58-39 108.7-95 123.7l-168.7 45c-9.6 2.6-19.9 .5-27.7-5.5S0 490 0 480l0-96c0-13.8 8.8-26 21.9-30.4l79.2-26.4c6.5-2.2 10.9-8.3 10.9-15.2l0-73.5c0-15.8 4.7-31.2 13.4-44.4L245.2 14.5c4.6-7.1 11.7-11.8 19.4-13.6c4.6-1.1 9.4-1.2 14.1-.1c3.5 .8 6.9 2.1 10 4.1z'],
        'clock': [512,'M464 256A208 208 0 1 1 48 256a208 208 0 1 1 416 0zM0 256a256 256 0 1 0 512 0A256 256 0 1 0 0 256zM232 120l0 136c0 8 4 15.5 10.7 20l96 64c11 7.4 25.9 4.4 33.3-6.7s4.4-25.9-6.7-33.3L280 243.2 280 120c0-13.3-10.7-24-24-24s-24 10.7-24 24z'],
        'calendar': [448,'M152 24c0-13.3-10.7-24-24-24s-24 10.7-24 24l0 40L64 64C28.7 64 0 92.7 0 128l0 16 0 48L0 448c0 35.3 28.7 64 64 64l320 0c35.3 0 64-28.7 64-64l0-256 0-48 0-16c0-35.3-28.7-64-64-64l-40 0 0-40c0-13.3-10.7-24-24-24s-24 10.7-24 24l0 40L152 64l0-40zM48 192l352 0 0 256c0 8.8-7.2 16-16 16L64 464c-8.8 0-16-7.2-16-16l0-256z'],
        'calendar-xmark': [448,'M128 0c13.3 0 24 10.7 24 24l0 40 144 0 0-40c0-13.3 10.7-24 24-24s24 10.7 24 24l0 40 40 0c35.3 0 64 28.7 64 64l0 16 0 48 0 256c0 35.3-28.7 64-64 64L64 512c-35.3 0-64-28.7-64-64L0 192l0-48 0-16C0 92.7 28.7 64 64 64l40 0 0-40c0-13.3 10.7-24 24-24zM400 192L48 192l0 256c0 8.8 7.2 16 16 16l320 0c8.8 0 16-7.2 16-16l0-256zm-95 89l-47 47 47 47c9.4 9.4 9.4 24.6 0 33.9s-24.6 9.4-33.9 0l-47-47-47 47c-9.4 9.4-24.6 9.4-33.9 0s-9.4-24.6 0-33.9l47-47-47-47c-9.4-9.4-9.4-24.6 0-33.9s24.6-9.4 33.9 0l47 47 47-47c9.4-9.4 24.6-9.4 33.9 0s9.4 24.6 0 33.9z'],
        'calendar-days': [448,'M128 0c17.7 0 32 14.3 32 32l0 32 128 0 0-32c0-17.7 14.3-32 32-32s32 14.3 32 32l0 32 48 0c26.5 0 48 21.5 48 48l0 48L0 160l0-48C0 85.5 21.5 64 48 64l48 0 0-32c0-17.7 14.3-32 32-32zM0 192l448 0 0 272c0 26.5-21.5 48-48 48L48 512c-26.5 0-48-21.5-48-48L0 192zm64 80l0 32c0 8.8 7.2 16 16 16l32 0c8.8 0 16-7.2 16-16l0-32c0-8.8-7.2-16-16-16l-32 0c-8.8 0-16 7.2-16 16zm128 0l0 32c0 8.8 7.2 16 16 16l32 0c8.8 0 16-7.2 16-16l0-32c0-8.8-7.2-16-16-16l-32 0c-8.8 0-16 7.2-16 16zm144-16c-8.8 0-16 7.2-16 16l0 32c0 8.8 7.2 16 16 16l32 0c8.8 0 16-7.2 16-16l0-32c0-8.8-7.2-16-16-16l-32 0zM64 400l0 32c0 8.8 7.2 16 16 16l32 0c8.8 0 16-7.2 16-16l0-32c0-8.8-7.2-16-16-16l-32 0c-8.8 0-16 7.2-16 16zm144-16c-8.8 0-16 7.2-16 16l0 32c0 8.8 7.2 16 16 16l32 0c8.8 0 16-7.2 16-16l0-32c0-8.8-7.2-16-16-16l-32 0zm112 16l0 32c0 8.8 7.2 16 16 16l32 0c8.8 0 16-7.2 16-16l0-32c0-8.8-7.2-16-16-16l-32 0c-8.8 0-16 7.2-16 16z'],
        'calendar-plus': [448,'M96 32l0 32L48 64C21.5 64 0 85.5 0 112l0 48 448 0 0-48c0-26.5-21.5-48-48-48l-48 0 0-32c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 32L160 64l0-32c0-17.7-14.3-32-32-32S96 14.3 96 32zM448 192L0 192 0 464c0 26.5 21.5 48 48 48l352 0c26.5 0 48-21.5 48-48l0-272zM224 248c13.3 0 24 10.7 24 24l0 56 56 0c13.3 0 24 10.7 24 24s-10.7 24-24 24l-56 0 0 56c0 13.3-10.7 24-24 24s-24-10.7-24-24l0-56-56 0c-13.3 0-24-10.7-24-24s10.7-24 24-24l56 0 0-56c0-13.3 10.7-24 24-24z'],
        'chevron-left': [320,'M9.4 233.4c-12.5 12.5-12.5 32.8 0 45.3l192 192c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L77.3 256 246.6 86.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0l-192 192z'],
        'chevron-right': [320,'M310.6 233.4c12.5 12.5 12.5 32.8 0 45.3l-192 192c-12.5 12.5-32.8 12.5-45.3 0s-12.5-32.8 0-45.3L242.7 256 73.4 86.6c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0l192 192z'],
        'chevron-down': [512,'M233.4 406.6c12.5 12.5 32.8 12.5 45.3 0l192-192c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L256 338.7 86.6 169.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3l192 192z'],
        'arrow-right': [448,'M438.6 278.6c12.5-12.5 12.5-32.8 0-45.3l-160-160c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L338.8 224 32 224c-17.7 0-32 14.3-32 32s14.3 32 32 32l306.7 0L233.4 393.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0l160-160z'],
        'rotate-left': [512,'M48.5 224L40 224c-13.3 0-24-10.7-24-24L16 72c0-9.7 5.8-18.5 14.8-22.2s19.3-1.7 26.2 5.2L98.6 96.6c87.6-86.5 228.7-86.2 315.8 1c87.5 87.5 87.5 229.3 0 316.8s-229.3 87.5-316.8 0c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0c62.5 62.5 163.8 62.5 226.3 0s62.5-163.8 0-226.3c-62.2-62.2-162.7-62.5-225.3-1L185 183c6.9 6.9 8.9 17.2 5.2 26.2s-12.5 14.8-22.2 14.8L48.5 224z'],
        'filter': [512,'M3.9 54.9C10.5 40.9 24.5 32 40 32l432 0c15.5 0 29.5 8.9 36.1 22.9s4.6 30.5-5.2 42.5L320 320.9 320 448c0 12.1-6.8 23.2-17.7 28.6s-23.8 4.3-33.5-3l-64-48c-8.1-6-12.8-15.5-12.8-25.6l0-79.1L9 97.3C-.7 85.4-2.8 68.8 3.9 54.9z'],
        'check': [448,'M438.6 105.4c12.5 12.5 12.5 32.8 0 45.3l-256 256c-12.5 12.5-32.8 12.5-45.3 0l-128-128c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0L160 338.7 393.4 105.4c12.5-12.5 32.8-12.5 45.3 0z'],
        'cross': [384,'M176 0c-26.5 0-48 21.5-48 48l0 80-80 0c-26.5 0-48 21.5-48 48l0 32c0 26.5 21.5 48 48 48l80 0 0 208c0 26.5 21.5 48 48 48l32 0c26.5 0 48-21.5 48-48l0-208 80 0c26.5 0 48-21.5 48-48l0-32c0-26.5-21.5-48-48-48l-80 0 0-80c0-26.5-21.5-48-48-48L176 0z'],
        'location-dot': [384,'M215.7 499.2C267 435 384 279.4 384 192C384 86 298 0 192 0S0 86 0 192c0 87.4 117 243 168.3 307.2c12.3 15.3 35.1 15.3 47.4 0zM192 128a64 64 0 1 1 0 128 64 64 0 1 1 0-128z'],
        'xmark': [384,'M342.6 150.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L192 210.7 86.6 105.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L146.7 256 41.4 361.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L192 301.3 297.4 406.6c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L237.3 256 342.6 150.6z'],
        'pen': [512,'M362.7 19.3L314.3 67.7 444.3 197.7l48.4-48.4c25-25 25-65.5 0-90.5L453.3 19.3c-25-25-65.5-25-90.5 0zm-71 71L58.6 323.5c-10.4 10.4-18 23.3-22.2 37.4L1 481.2C-1.5 489.7 .8 498.8 7 505s15.3 8.5 23.7 6.1l120.3-35.4c14.1-4.2 27-11.8 37.4-22.2L421.7 220.3 291.7 90.3z'],
        'print': [512,'M128 0C92.7 0 64 28.7 64 64l0 96 64 0 0-96 226.7 0L384 93.3l0 66.7 64 0 0-66.7c0-17-6.7-33.3-18.7-45.3L400 18.7C388 6.7 371.7 0 354.7 0L128 0zM384 352l0 32 0 64-256 0 0-64 0-16 0-16 256 0zm64 32l32 0c17.7 0 32-14.3 32-32l0-96c0-35.3-28.7-64-64-64L64 192c-35.3 0-64 28.7-64 64l0 96c0 17.7 14.3 32 32 32l32 0 0 64c0 35.3 28.7 64 64 64l256 0c35.3 0 64-28.7 64-64l0-64zM432 248a24 24 0 1 1 0 48 24 24 0 1 1 0-48z'],
        'code': [640,'M392.8 1.2c-17-4.9-34.7 5-39.6 22l-128 448c-4.9 17 5 34.7 22 39.6s34.7-5 39.6-22l128-448c4.9-17-5-34.7-22-39.6zm80.6 120.1c-12.5 12.5-12.5 32.8 0 45.3L562.7 256l-89.4 89.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0l112-112c12.5-12.5 12.5-32.8 0-45.3l-112-112c-12.5-12.5-32.8-12.5-45.3 0zm-306.7 0c-12.5-12.5-32.8-12.5-45.3 0l-112 112c-12.5 12.5-12.5 32.8 0 45.3l112 112c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L77.3 256l89.4-89.4c12.5-12.5 12.5-32.8 0-45.3z'],
        'download': [512,'M288 32c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 242.7-73.4-73.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3l128 128c12.5 12.5 32.8 12.5 45.3 0l128-128c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L288 274.7 288 32zM64 352c-35.3 0-64 28.7-64 64l0 32c0 35.3 28.7 64 64 64l384 0c35.3 0 64-28.7 64-64l0-32c0-35.3-28.7-64-64-64l-101.5 0-45.3 45.3c-25 25-65.5 25-90.5 0L165.5 352 64 352zm368 56a24 24 0 1 1 0 48 24 24 0 1 1 0-48z'],
        'rss': [448,'M0 64C0 46.3 14.3 32 32 32c229.8 0 416 186.2 416 416c0 17.7-14.3 32-32 32s-32-14.3-32-32C384 253.6 226.4 96 32 96C14.3 96 0 81.7 0 64zM0 416a64 64 0 1 1 128 0A64 64 0 1 1 0 416zM32 160c159.1 0 288 128.9 288 288c0 17.7-14.3 32-32 32s-32-14.3-32-32c0-123.7-100.3-224-224-224c-17.7 0-32-14.3-32-32s14.3-32 32-32z'],
        'google': [488,'M488 261.8C488 403.3 391.1 504 248 504 110.8 504 0 393.2 0 256S110.8 8 248 8c66.8 0 123 24.5 166.3 64.9l-67.5 64.9C258.5 52.6 94.3 116.6 94.3 256c0 86.5 69.1 156.6 153.7 156.6 98.2 0 135-70.4 140.8-106.9H248v-85.3h236.1c2.3 12.7 3.9 24.9 3.9 41.4z'],
    };
    const kerek = (rajz) => '<svg class="ik" viewBox="0 0 512 512" style="width:1em" aria-hidden="true">' + rajz + '</svg>';
    // Szentségmutató és információ: ezekhez nincs megfelelő kész ikon.
    const SAJAT = {
        imadas: kerek('<circle cx="256" cy="178" r="80"></circle><path fill="none" stroke="currentColor" stroke-width="36" stroke-linecap="round" d="M256 62L256 18M338 96L369.1 64.9M372 178L416 178M338 260L369.1 291.1M174 260L142.9 291.1M140 178L96 178M174 96L142.9 64.9M256 282V470M166 486H346M214 372H298"></path>'),
        info: kerek('<circle cx="256" cy="256" r="216" fill="none" stroke="currentColor" stroke-width="40"></circle><circle cx="256" cy="156" r="30"></circle><path fill="none" stroke="currentColor" stroke-width="44" stroke-linecap="round" d="M256 238V362"></path>'),
    };
    const ikon = (nev, osztaly) => {
        if (SAJAT[nev]) return SAJAT[nev];
        const [sz, rajz] = IKONOK[nev];
        return '<svg class="ik' + (osztaly ? ' ' + osztaly : '') + '" viewBox="0 0 ' + sz + ' 512" style="width:' + +(sz / 512).toFixed(4) + 'em" aria-hidden="true"><path d="' + rajz + '"></path></svg>';
    };
    const dupla = (nev) => {
        const [sz, rajz] = IKONOK[nev], w = +sz + 190;
        return '<svg class="ik" viewBox="0 0 ' + w + ' 512" style="width:' + +(w / 512).toFixed(4) + 'em" aria-hidden="true"><path d="' + rajz + '"></path><path transform="translate(190 0)" d="' + rajz + '"></path></svg>';
    };

    const HONAPOK = ['január', 'február', 'március', 'április', 'május', 'június', 'július', 'augusztus', 'szeptember', 'október', 'november', 'december'];
    const HO_ROVIDEN = ['jan.', 'febr.', 'márc.', 'ápr.', 'máj.', 'jún.', 'júl.', 'aug.', 'szept.', 'okt.', 'nov.', 'dec.'];
    const NAPOK = ['vasárnap', 'hétfő', 'kedd', 'szerda', 'csütörtök', 'péntek', 'szombat'];
    const NAP_ROVIDEN = ['vas.', 'hétfő', 'kedd', 'sze.', 'csüt.', 'pént.', 'szo.'];
    // [azonosító, a szűrő neve, mi nincs a héten, ikon]
    const FAJTAK = [
        ['', 'Minden alkalom', 'ismert alkalom', 'calendar-week'],
        ['mise', 'Mise(félék)', 'szentmise', 'church'],
        ['imadas', 'Szentségimádások', 'szentségimádás', 'imadas'],
        ['gyontatas', 'Gyóntatások', 'gyóntatás', 'comments'],
        ['egyeb', 'Egyéb imaalkalmak', 'egyéb imaalkalom', 'hands-praying'],
    ];
    const ZARVA = { szuroNyitva: false, dp: false, menu: false, kod: false, reszlet: '', fel: false };

    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => '&#' + c.charCodeAt(0) + ';');
    const nagy = (s) => s.charAt(0).toUpperCase() + s.slice(1);
    const ha = (feltetel, mi) => (feltetel ? mi : '');
    const osztaly = (...l) => l.filter(Boolean).join(' ');

    // A napok sorszámok (1970 óta eltelt napok), így az óraátállítás nem zavar bele.
    const szam = (iso) => { const [e, h, n] = iso.split('-'); return Date.UTC(+e, h - 1, +n) / 864e5; };
    const iso = (n) => new Date(n * 864e5).toISOString().slice(0, 10);
    const datum = (n) => { const d = new Date(n * 864e5); return { ev: d.getUTCFullYear(), ho: d.getUTCMonth(), nap: d.getUTCDate(), het: d.getUTCDay() }; };
    const honappal = (n, k) => {
        const d = datum(n), utolso = new Date(Date.UTC(d.ev, d.ho + k + 1, 0)).getUTCDate();
        return Date.UTC(d.ev, d.ho + k, Math.min(d.nap, utolso)) / 864e5;
    };

    // A meglévő elemeket igazítja az új képhez, nem cseréli őket: így megmarad a fókusz, és
    // a szűrő halványítása átúszik.
    function igazit(regi, uj) {
        if (regi.nodeType === 3) { if (regi.data !== uj.data) regi.data = uj.data; return; }
        for (const { name, value } of [...uj.attributes]) if (regi.getAttribute(name) !== value) regi.setAttribute(name, value);
        for (const { name } of [...regi.attributes]) if (!uj.hasAttribute(name)) regi.removeAttribute(name);
        const r = [...regi.childNodes], u = [...uj.childNodes];
        u.forEach((x, i) => {
            if (!r[i]) regi.appendChild(x);
            else if (r[i].nodeName !== x.nodeName) regi.replaceChild(x, r[i]);
            else igazit(r[i], x);
        });
        r.slice(u.length).forEach((x) => x.remove());
    }

    class Doboz {
        constructor(gyoker, adat) {
            this.gyoker = gyoker;
            this.adat = adat;
            this.ma = szam(adat.ma);
            this.elso = szam(adat.elso);
            this.utolso = szam(adat.utolso);
            this.napirend = adat.napok.split('.').map((nap) => (nap ? nap.split(',').map((i) => adat.alkalmak[i]) : []));
            // Visszalépéskor az a hét jön elő, amelyiket a látogató nézte.
            const [ut] = performance.getEntriesByType('navigation'), nezett = ut && ut.type === 'back_forward' && history.state && history.state.miserendHet;
            this.allapot = { kezd: this.hatarok(nezett || this.ma), szuro: '', ...ZARVA };

            gyoker.innerHTML = '<div class="panel panel-primary"></div>';
            this.panel = gyoker.firstChild;
            const keskeny = window.matchMedia('(max-width: 575.98px), (min-width: 768px) and (max-width: 991.98px)');
            this.telefon = keskeny.matches;
            keskeny.addEventListener('change', () => { this.telefon = keskeny.matches; this.rajzol(); });
            this.rajzol();

            gyoker.addEventListener('click', (e) => {
                // A részletek a sor gombja fölött vannak (l. buborek), de a kattintás a gombé.
                const g = e.target.closest('[data-tesz]') || (e.target.closest('.ml-tartalom') && e.target.closest('.ml-nap').querySelector('.ml-nyit'));
                if (g && gyoker.contains(g)) this[g.dataset.tesz](g.dataset.ertek, g);
            });
            gyoker.addEventListener('pointerover', (e) => {
                const r = e.target.closest('.ml-sor');
                this.buborek(e.pointerType !== 'touch' && r && r.closest('.ml-tartalom') ? r : null);
            });
            gyoker.addEventListener('pointerleave', () => this.buborek(null));
            document.addEventListener('keydown', (e) => {
                if (e.key !== 'Escape') return;
                this.buborek(null);
                if (this.nyitva()) this.bezar();
            });
            // Nyitva hagyott lap: éjfél után a „Ma” az új napra kerül.
            const maiNap = () => new Date().toLocaleDateString('sv', { timeZone: 'Europe/Budapest' });
            let mai = maiNap();
            document.addEventListener('visibilitychange', () => {
                if (document.hidden || maiNap() === mai) return;
                mai = maiNap();
                const { kezd } = this.allapot, regi = this.ma;
                this.ma = szam(mai);
                this.valtoztat({ kezd: this.hatarok(kezd === regi ? this.ma : kezd) });
            });
        }

        // ---- Az adat ----

        napi(n) { return this.napirend[n - this.elso] || []; }
        talal(a) { return !this.allapot.szuro || a.fajta === this.allapot.szuro; }
        unnepe(n) { return this.adat.unnepek[iso(n)] || ''; }
        /** Ami az alkalom neve után áll. */
        reszletei(a) {
            if (a.reszletei) return a.reszletei;
            const r = [];
            if (!a.ido) r.push({ jel: ikon('clock'), szoveg: 'időpont ismeretlen' });
            for (const [kep, nev] of a.jelek || []) r.push({ jel: '<span class="ml-maszk" style="--kep:url(/cal_images/types/' + kep.replace(/[^\w-]/g, '') + '.png)"></span>', szoveg: nev });
            if (a.nyelv) r.push({ jel: a.zaszlo ? '<img class="ml-zaszlo" alt="" src="/cal_images/flags/' + a.zaszlo.replace(/[^\w-]/g, '') + '.svg">' : ikon('comments'), szoveg: a.nyelv });
            if (a.ritus && a.ritus !== a.cim) r.push({ jel: ikon('cross'), szoveg: a.ritus });
            if (a.hely) r.push({ jel: ikon('location-dot'), szoveg: a.hely, terkep: a.terkep });
            if (a.megjegyzes) r.push({ jel: ikon('info'), szoveg: a.megjegyzes });
            return (a.reszletei = r);
        }

        // ---- Feliratok ----

        /** A hét napja és a dátum; a két közeli napon szóval, és ha elfér, a hét napjával. */
        cimke(n) {
            const d = datum(n), nap = NAPOK[d.het], tav = n - this.ma, rovid = HO_ROVIDEN[d.ho] + ' ' + d.nap + '.';
            if (tav === 0 || tav === 1) return [tav ? 'Holnap' : 'Ma', (this.telefon ? '' : nap + ', ') + rovid];
            return [nagy(nap), rovid];
        }
        /**
         * Miért van egy nap az ünnepek listájában: az ünnep neve, vagy ami aznap más, mint a heti
         * rend szerint egy héttel előbb és később.
         */
        miert(n) {
            const alkalmi = this.napi(n).filter((a) => a.alkalmi), azonos = (a, b) => ['ido', 'cim', 'hely', 'megjegyzes'].every((k) => a[k] === b[k]);
            const mas = alkalmi.filter((a) => ![n - 7, n + 7].some((m) => this.napi(m).some((b) => !b.alkalmi && azonos(a, b))));
            return this.unnepe(n) || (mas.length ? mas : alkalmi).map((a) => [(a.ido ? a.ido + '\u00a0' : '') + a.cim, a.hely, a.megjegyzes].filter(Boolean).join(', ')).join('; ');
        }
        /** Az évet csak fél évnél távolabb írjuk ki, ahol a hónap magában félreérthető. */
        evszam(n) { return Math.abs(n - this.ma) > 180 ? datum(n).ev + '. ' : ''; }
        idoszak(a, b) {
            const x = datum(a), y = datum(b), ev = this.evszam(a), h = this.telefon && (ev || x.ho !== y.ho) ? HO_ROVIDEN : HONAPOK;
            return nagy(ev + h[x.ho] + ' ' + x.nap + (x.ho === y.ho ? '–' : '. – ' + h[y.ho] + ' ') + y.nap + '.');
        }
        teljes(n) { const d = datum(n); return nagy(NAPOK[d.het]) + ', ' + this.evszam(n) + HONAPOK[d.ho] + ' ' + d.nap + '.'; }

        // ---- Mit tesznek a gombok ----

        valtoztat(uj) { Object.assign(this.allapot, uj); this.rajzol(); }
        nyitva() { const a = this.allapot; return a.szuroNyitva || a.dp || a.menu || a.kod || !!a.reszlet; }
        hatarok(n) { return Math.min(Math.max(n, this.elso), this.utolso - 6); }
        megy(n, dp) {
            const kezd = this.hatarok(+n);
            this.valtoztat({ ...ZARVA, dp: !!dp, kezd });
            history.replaceState({ ...history.state, miserendHet: kezd }, '');
        }
        lep(n, gomb, dp) { this.megy(n, dp); if (gomb.disabled || !gomb.isConnected) this.fokusz(); }
        elozoHet(_, gomb) { this.lep(this.allapot.kezd - 7, gomb); }
        kovHet(_, gomb) { this.lep(this.allapot.kezd + 7, gomb); }
        maiNapra() { this.megy(this.ma); this.fokusz(); }
        honapLepes(k, gomb) { this.lep(honappal(this.allapot.kezd, +k), gomb, true); }
        ugras(n) { this.megy(n); this.fokusz(); }
        bezar() { this.valtoztat(ZARVA); this.fokusz(); }
        szur(szuro) { this.valtoztat({ ...ZARVA, szuro }); this.fokusz(); }
        /** Bezárás után a fókusz arra a gombra tér vissza, amelyik nyitott; ha az eltűnt, a dátumra. */
        fokusz() {
            const g = this.nyito && this.nyito.isConnected ? this.nyito : this.gyoker.querySelector('.ml-datum');
            if (g) g.focus({ preventScroll: true });
            this.nyito = null;
        }
        nyit(mi, gomb) {
            const nyitva = this.allapot[mi];
            this.nyito = gomb;
            this.valtoztat({ ...ZARVA, [mi]: !nyitva });
        }
        /** Az alsó sor ablakai a sáv alatt nyílnak, vagy fölötte, ha ott már vége a képernyőnek. */
        eszkoz(mi, gomb) {
            const b = gomb.getBoundingClientRect(), lent = window.innerHeight - b.bottom, nyitva = this.allapot[mi];
            const magas = mi === 'menu' ? (this.telefon ? 164 : 132) : (this.telefon ? 280 : 160);
            this.nyito = gomb;
            this.valtoztat({ ...ZARVA, [mi]: !nyitva, fel: !nyitva && lent < magas && b.top > lent });
        }
        /** A nap részletei a sortól lefelé nyílnak; fölfelé csak akkor, ha lent nem férnek ki, fönt viszont igen. */
        reszletek(kulcs, gomb) {
            this.nyito = gomb;
            this.valtoztat({ ...ZARVA, reszlet: kulcs });
            const lap = this.gyoker.querySelector('.ml-lap').getBoundingClientRect();
            if (lap.bottom > window.innerHeight && gomb.getBoundingClientRect().bottom >= lap.height) this.valtoztat({ fel: true });
            this.gyoker.querySelector('.ml-bezar').focus({ preventScroll: true });
        }

        /** Ha egy részletnek csak az eleje fér ki, az egér alatt az egész olvasható, a lap fölött lebegve. */
        buborek(sor) {
            if (this.buborekSora === sor) return;
            this.buborekSora = sor;
            this.gyoker.querySelectorAll('.ml-buborek').forEach((b) => b.remove());
            const t = sor && sor.querySelector('.ml-szoveg');
            if (!t || (t.scrollWidth <= t.clientWidth && t.scrollHeight <= t.clientHeight)) return;
            const b = document.createElement('div');
            b.className = 'ml-buborek';
            b.setAttribute('aria-hidden', 'true'); // a felolvasó a levágott szöveget is egészben mondja
            b.textContent = t.textContent.length > 600 ? t.textContent.slice(0, 600) + '…' : t.textContent; // az egész a nap részleteinél van
            this.gyoker.appendChild(b);
            // A részlet alatt áll, vele egy vonalban, hogy az alkalom neve látsszon; ha ott már vége a képernyőnek, fölötte.
            const lap = this.gyoker.getBoundingClientRect(), s = sor.getBoundingClientRect(), hely = lap.right - s.left + 12;
            b.style.maxWidth = Math.min(400, Math.max(260, hely)) + 'px';
            const { width, height } = b.getBoundingClientRect(), bal = Math.max(0, Math.min(s.left - lap.left - 12, lap.width - width));
            const fent = s.bottom + height + 10 > window.innerHeight && s.top > height + 10;
            b.classList.toggle('ml-fent', fent);
            b.style.left = bal + 'px';
            b.style.top = (fent ? s.top - height - 8 : s.bottom + 8) - lap.top + 'px';
            b.style.setProperty('--nyil', s.left - lap.left - bal + 'px');
        }

        // ---- A kép ----

        rajzol() {
            this.buborek(null);
            const fedo = '<div class="ml-fedo" data-tesz="bezar"' + ha(!this.nyitva(), ' hidden') + '></div>';
            const reszek = this.adat.alkalmak.length
                ? [this.fej(), fedo, this.lapozo(), this.het(), this.alkalmiak(), this.eszkozok()]
                : ['<div class="panel-heading ml-fej"><h4 class="panel-title">Miserend</h4></div>', fedo, '<div class="ml-het ml-ismeretlen">'
                    + this.uzenet('Ehhez a templomhoz nincs ismert miserend', '<span>Ha tudod, mikor van szentmise, küldd be a „Javítás” gombbal.</span>') + '</div>', this.eszkozok()];
            // Csak ahhoz a részhez nyúlunk, amelyik változott: egy menü nyitása nem építi újra a hetet.
            if (!this.kint) this.panel.innerHTML = reszek.join('');
            else reszek.forEach((resz, i) => {
                if (resz === this.kint[i]) return;
                const uj = document.createElement('template');
                uj.innerHTML = resz;
                igazit(this.panel.children[i], uj.content.firstChild);
            });
            this.kint = reszek;
        }
        /** Ezen a lapon lehet javítani: a szerkeszthető naptár, a megadott héttel. */
        javitas(n) { return '/templom/' + this.adat.templom + '?javitas=1' + (n === undefined ? '' : '&amp;datum=' + iso(n)) + '#miserend'; }

        fej() {
            const { szuro, szuroNyitva, kezd } = this.allapot;
            return '<div class="panel-heading ml-fej"><h4 class="panel-title">Miserend</h4><div class="ml-fejgombok">'
                + '<button type="button" class="btn ml-szures" aria-label="Vissza a mai naphoz" title="Vissza a mai naphoz" data-tesz="maiNapra"' + ha(kezd === this.ma, ' hidden') + '>' + ikon('rotate-left') + '<span>Ma</span></button>'
                + '<div><button type="button" class="btn ml-szures" aria-expanded="' + szuroNyitva + '" title="Szűrés" data-tesz="nyit" data-ertek="szuroNyitva"><span class="ml-cimke"><span>' + ikon('filter', 'ml-tolcser') + '<span>' + FAJTAK.find((f) => f[0] === szuro)[1] + '</span></span>'
                // A gomb olyan széles, mint a leghosszabb név, ezért választáskor semmi nem mozdul mellette.
                + FAJTAK.map((f) => '<i aria-hidden="true">' + f[1] + '</i>').join('') + '</span>' + ikon('chevron-down', 'ml-le') + '</button>'
                + ha(szuroNyitva, '<div class="ml-menu" role="group" aria-label="Szűrés">' + FAJTAK.map(([id, nev, , jel]) => '<button type="button" class="ml-tetel' + ha(id === szuro, ' ml-be') + '" aria-pressed="' + (id === szuro) + '" data-tesz="szur" data-ertek="' + id + '">' + ikon(jel) + '<span>' + nev + '</span>' + ha(id === szuro, ikon('check')) + '</button>').join('') + '</div>')
                + '</div></div></div>';
        }

        lapozo() {
            const { kezd, dp } = this.allapot, cim = this.idoszak(kezd, kezd + 6), eleje = kezd <= this.elso, vege = kezd >= this.utolso - 6;
            const nyil = (irany, felirat, tilt, tesz) => '<button type="button" class="btn btn-default ml-nyil" aria-label="' + felirat + '" title="' + felirat + '" data-tesz="' + tesz + '"' + ha(tilt, ' disabled') + '>' + ikon('chevron-' + irany) + '</button>';
            return '<div class="ml-lapozo">' + nyil('left', 'Előző hét', eleje, 'elozoHet')
                + '<button type="button" class="ml-datum' + ha(this.telefon && cim.length > 20, ' ml-szuk') + '" title="Ugrás egy napra" aria-expanded="' + dp + '" data-tesz="nyit" data-ertek="dp"><span class="ml-hely">' + ikon('calendar-days') + '</span><span aria-live="polite">' + cim + '</span>' + ikon('chevron-down', 'ml-le') + '</button>'
                + ha(dp, this.datumvalaszto(kezd, eleje, vege)) + nyil('right', 'Következő hét', vege, 'kovHet') + '</div>';
        }

        /** Az első látott nap hónapja, mindig hat teljes hét, hogy a tábla mérete ne változzon. */
        datumvalaszto(kezd, eleje, vege) {
            const d = datum(kezd), elseje = kezd - d.nap + 1, sarok = elseje - (datum(elseje).het + 6) % 7;
            const holep = (irany, felirat, tilt, k) => '<button type="button" class="ml-holep" aria-label="' + felirat + '" title="' + felirat + '" data-tesz="honapLepes" data-ertek="' + k + '"' + ha(tilt, ' disabled') + '>' + dupla('chevron-' + irany) + '</button>';
            const mi = FAJTAK.find((f) => f[0] === this.allapot.szuro)[2];
            const napok = Array.from({ length: 42 }, (_, i) => {
                const n = sarok + i, x = datum(n), oszlop = i % 7, sav = n >= kezd && n <= kezd + 6, van = this.napi(n).some((a) => this.talal(a));
                const o = osztaly('ml-d', van && 'van', x.ho !== d.ho && 'mas', sav && 'sav', sav && (n === kezd || !oszlop) && 'bal', sav && (n === kezd + 6 || oszlop === 6) && 'jobb', n === kezd && 'elso', n === this.ma && 'mai');
                return '<button type="button" class="' + o + '" aria-label="' + x.ev + '. ' + HONAPOK[x.ho] + ' ' + x.nap + '., ' + NAPOK[x.het] + ha(van, ', van ' + mi) + '" aria-pressed="' + (n === kezd) + '" data-tesz="ugras" data-ertek="' + n + '"' + ha(n < this.elso || n > this.utolso, ' disabled') + '>' + x.nap + '</button>';
            }).join('');
            return '<div class="ml-naptar" role="group" aria-label="Ugrás egy napra"><div class="ml-nfej">' + holep('left', 'Egy hónappal korábban', eleje, -1) + '<span>' + d.ev + '. ' + HONAPOK[d.ho] + '</span>' + holep('right', 'Egy hónappal később', vege, 1)
                + '</div><div class="ml-racs"><b>H</b><b>K</b><b>Sze</b><b>Cs</b><b>P</b><b>Szo</b><b>V</b>' + napok + '</div><p class="ml-magyarazat">A ponttal jelölt napokon van ' + mi + '.</p></div>';
        }

        het() {
            const { kezd, szuro } = this.allapot, napok = [0, 1, 2, 3, 4, 5, 6].map((i) => kezd + i);
            const ures = !napok.some((n) => this.napi(n).some((a) => this.talal(a)));
            return '<div class="ml-het' + ha(ures, ' ml-takart') + '">' + napok.map((n) => this.sor(n)).join('') + ha(ures, this.uresHet(kezd, szuro)) + '</div>';
        }
        uresHet(kezd, szuro) {
            const nev = FAJTAK.find((f) => f[0] === szuro)[2];
            let kov = kezd + 7;
            while (kov <= this.utolso && !this.napi(kov).some((a) => this.talal(a))) kov++;
            const van = kov <= this.utolso, d = datum(kov), ido = van && this.napi(kov).filter((a) => this.talal(a) && a.ido).map((a) => a.ido)[0];
            const tipp = szuro === 'imadas' && this.adat.imadasLent ? 'Nézd meg lejjebb a „Szentségimádások a következő időben” részt is.'
                : szuro && this.adat.leirasLent ? 'Nézd meg a „Kapcsolódó információk” részt is, ott gyakran írnak róla.'
                : 'Később sincs ismert alkalom.';
            return this.uzenet('Erre a hétre nincs ' + nev + ' a miserendben',
                '<span>' + (van ? 'Legközelebb: ' + this.evszam(kov) + HONAPOK[d.ho] + ' ' + d.nap + '., ' + NAPOK[d.het] + ha(ido, ', ' + ido) : tipp) + '</span>'
                + '<div class="ml-gombok">' + ha(van, '<button type="button" class="btn btn-default ml-fo" data-tesz="ugras" data-ertek="' + kov + '">Ugrás erre a napra</button>')
                + ha(szuro, '<button type="button" class="btn btn-default" data-tesz="szur" data-ertek="">Minden alkalom mutatása</button>') + '</div>');
        }
        uzenet(cim, tobbi) { return '<div class="ml-uzenet"><span class="ml-korong">' + ikon('calendar-xmark') + '</span><strong>' + cim + '</strong>' + tobbi + '</div>'; }

        /** Az ünnepek mindig mától számítanak, ezért lapozás közben ez a rész nem változik. */
        alkalmiak() {
            const napok = [];
            let tobb = false;
            for (let n = this.ma + 7; n <= Math.min(this.ma + 90, this.utolso); n++) {
                if (!this.napi(n).some((a) => a.alkalmi)) continue;
                if (napok.length === 10) { tobb = true; break; }
                napok.push(n);
            }
            return '<div>' + ha(napok.length, '<h4 class="ml-szakasz">Közelgő ünnepek és alkalmi misék</h4>' + napok.map((n) => this.unnepsor(n)).join('') + ha(tobb, '<p class="ml-tovabb">A további alkalmakhoz lapozz előre.</p>')) + '</div>';
        }

        /** Egy alkalom sora: az időpontja, a neve és a saját részletei. */
        alkalom(a, halvany) {
            return '<li' + ha(halvany, ' class="ml-halvany" aria-hidden="true"') + '>' + this.ido(a) + '<div class="ml-reszletek"><span class="ml-nev">' + esc(a.cim) + '</span>'
                + this.reszletei(a).map((r) => '<span class="ml-sor"><span class="ml-jel">' + r.jel + '</span><span class="ml-szoveg">' + esc(r.szoveg) + '</span></span>').join('') + '</div></li>';
        }
        ido(a) { return a.ido ? '<time class="ml-ido">' + a.ido + '</time>' : '<span class="ml-ido">?</span>'; }

        /** A hét egy napja. */
        sor(n) {
            const l = this.napi(n), unnep = this.unnepe(n), talalat = l.some((a) => this.talal(a)), [cim, alcim] = this.cimke(n);
            return this.nap(n, 'h', osztaly(n === this.ma && 'ml-ma', !l.length && 'ml-nincs', l.length > 1 ? 'ml-tobb' : l.length && !unnep && 'ml-egy'),
                '<h5><span>' + cim + '</span><small>' + alcim + '</small></h5><div class="ml-tartalom"' + ha(l.length && !talalat, ' aria-hidden="true"') + '>' + ha(unnep, '<p class="ml-unnep">' + esc(unnep) + '</p>')
                + (l.length ? '<ul class="ml-idok">' + l.map((a) => this.alkalom(a, talalat && !this.talal(a))).join('') + '</ul>' : '<p class="ml-semmi">Nincs szentmise</p>') + '</div>');
        }
        /** Az ünnepek listájának egy napja: egy rövid sor, az időpontok a nap részleteinél vannak. */
        unnepsor(n) {
            const d = datum(n), talalat = this.napi(n).some((a) => this.talal(a));
            return this.nap(n, 'u', 'ml-kozelgo', '<h5>' + nagy((this.telefon ? HO_ROVIDEN : HONAPOK)[d.ho]) + ' ' + d.nap + '., <small>' + (this.telefon ? NAP_ROVIDEN : NAPOK)[d.het] + '</small></h5>'
                + '<div class="ml-tartalom ml-sor"' + ha(!talalat, ' aria-hidden="true"') + '><span class="ml-szoveg">' + esc(this.miert(n)) + '</span></div>');
        }
        /** Egy nap sora: az egész sor gomb, ami a nap részleteit nyitja. */
        nap(n, hol, fajta, tartalom) {
            const l = this.napi(n), kulcs = hol + n, nyitva = this.allapot.reszlet === kulcs;
            return '<div class="' + osztaly('ml-nap', fajta, l.length && !l.some((a) => this.talal(a)) && 'ml-kiesik') + '">' + tartalom
                + ha(l.length, '<button type="button" class="ml-nyit" aria-haspopup="dialog" aria-expanded="' + nyitva + '" aria-label="Részletek: ' + this.teljes(n) + '" data-tesz="reszletek" data-ertek="' + kulcs + '">' + ikon('chevron-right') + '</button>')
                + ha(nyitva, this.lap(n, l, this.unnepe(n))) + '</div>';
        }

        /** Egy nap minden részlete. */
        lap(n, l, unnep) {
            const sorok = l.map((a) => {
                const r = this.reszletei(a).slice();
                if (a.hossz) r.push({ jel: ikon('clock'), szoveg: a.hossz });
                if (a.ismetles) r.push({ jel: ikon('calendar'), szoveg: a.ismetles });
                const tenyek = r.map((x) => '<span class="ml-sor"><span class="ml-jel">' + x.jel + '</span><span class="ml-szoveg">' + (x.terkep ? '<a href="' + esc(x.terkep) + '" target="_blank" rel="noopener noreferrer">' + esc(x.szoveg) + '</a>' : esc(x.szoveg)) + '</span></span>').join('');
                return '<div class="ml-lapsor">' + this.ido(a) + '<div><strong>' + esc(a.cim) + '</strong>' + tenyek + '</div></div>';
            }).join('');
            return '<div class="ml-lap' + ha(this.allapot.fel, ' ml-fel') + '" role="dialog" aria-label="' + this.teljes(n) + '"><div class="ml-lapfej"><div><strong>' + this.teljes(n) + '</strong>' + ha(unnep, '<small>' + esc(unnep) + '</small>') + '</div>'
                + '<button type="button" class="ml-bezar" aria-label="Bezárás" title="Bezárás" data-tesz="bezar">' + ikon('xmark') + '</button></div>' + sorok
                + '<div class="ml-lapalj"><a class="btn btn-default" rel="nofollow" href="' + this.javitas(n) + '">' + ikon('pen') + '<span>Javaslat küldése</span>' + ikon('arrow-right', 'ml-tova') + '</a></div></div>';
        }

        eszkozok() {
            const { menu, kod, fel, kezd } = this.allapot, lapja = this.adat.domain + '/templom/' + this.adat.templom, felfele = ha(fel, ' ml-fel');
            const tetel = (href, jel, nev, egyeb) => '<a class="ml-tetel" data-tesz="bezar" href="' + esc(href) + '"' + (egyeb || '') + '>' + ikon(jel) + '<span>' + nev + '</span></a>';
            const lenyilo = (mi, jel, nev, nyitva) => '<button type="button" class="ml-eszkoz" aria-expanded="' + nyitva + '" data-tesz="eszkoz" data-ertek="' + mi + '">' + ikon(jel) + '<span>' + nev + ha(mi === 'menu', ikon('chevron-down', 'ml-le')) + '</span></button>';
            return '<div class="ml-also"><div class="ml-eszkozok"><a class="ml-eszkoz" href="' + esc(lapja) + '/nyomtat" title="Nyomtatható miserend (A4)">' + ikon('print') + '<span>Nyomtatás' + ikon('arrow-right', 'ml-tova') + '</span></a>'
                + lenyilo('menu', 'calendar-plus', 'Naptár', menu)
                + '<a class="ml-eszkoz" rel="nofollow" href="' + this.javitas(kezd === this.ma ? undefined : kezd) + '" title="Javítás beküldése">' + ikon('pen') + '<span>Javítás' + ikon('arrow-right', 'ml-tova') + '</span></a>'
                + lenyilo('kod', 'code', 'Beépítés', kod) + '</div>'
                + ha(menu, '<div class="ml-menu ml-naptarmenu' + felfele + '" role="group" aria-label="Naptár">'
                    + tetel(lapja + '/ical', 'download', 'Letöltés (.ics)', ' download')
                    + tetel(lapja.replace(/^https?:/, 'webcal:') + '/ical', 'rss', 'Feliratkozás (webcal)')
                    + tetel('https://calendar.google.com/calendar/r?cid=' + encodeURIComponent(lapja + '/ical'), 'google', 'Hozzáadás a Google Naptárhoz', ' target="_blank" rel="noopener noreferrer"') + '</div>')
                + ha(kod, '<div class="ml-kod' + felfele + '" role="group" aria-label="Beépítés">A naptár widget egyszerűen beépíthető más honlapba egy iframe segítségével.<code>'
                    + esc('<iframe src="' + lapja + '/widget" width="320" height="480" frameborder="0" scrolling="no"></iframe>')
                    + '</code>Állítsd a width/height értékeket vagy alkalmazz responsive CSS-t (pl. max-width:100%; height:auto;) a megjelenéshez.</div>') + '</div>';
        }
    }

    // Régi böngészőben (kb. 2021 előtt) szétesne az elrendezés: ott a szerver listája marad.
    if (window.CSS && CSS.supports('inset', '0')) window.MiserendDoboz = {
        /** Hiba esetén a szerver listája marad a helyén. */
        indit(gyoker, adat) {
            const tartalek = gyoker.innerHTML;
            try {
                return new Doboz(gyoker, adat);
            } catch (e) {
                gyoker.innerHTML = tartalek;
                gyoker.classList.remove('ml-indul');
                console.error('Miserend-doboz:', e);
                return null;
            }
        },
    };
})();
