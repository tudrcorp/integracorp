<x-filament-panels::page fullHeight>
    @php
        $board = $this->board();
        $case = $this->openCase();
        $mark = function (string $name): string {
            $parts = preg_split('/\s+/u', trim($name)) ?: [];
            $letters = mb_strtoupper(mb_substr((string) ($parts[0] ?? ''), 0, 1).mb_substr((string) ($parts[1] ?? ''), 0, 1));

            return $letters !== '' ? $letters : '?';
        };
    @endphp

    <style>
        /* Pantalla completa (layout propio, sin menú lateral ni barra superior). */
        .crm-fullscreen { background: #f3f6fa; }
        .dark .crm-fullscreen { background: rgb(9 15 29); }
        .crm-fullscreen .fi-page,
        .crm-fullscreen .fi-page-header-main-ctn,
        .crm-fullscreen .fi-page-main,
        .crm-fullscreen .fi-page-content { padding: 0; margin: 0; gap: 0; max-width: none; }

        @media (min-width: 1101px) {
            html.fi:has(.crm-inbox),
            .crm-fullscreen:has(.crm-inbox) { height: 100dvh; max-height: 100dvh; overflow: hidden; }

            .crm-fullscreen .crm-inbox {
                position: fixed;
                inset: 0;
                height: 100dvh;
                display: flex;
                flex-direction: column;
                overflow: hidden;
            }

            .crm-fullscreen .crm-board { flex: 1 1 auto; min-height: 0; height: auto; }
        }

        .crm-inbox {
            --crm-line: #d3deeb;
            --crm-line-strong: #c2d1e2;
            --crm-panel: #ffffff;
            --crm-raised: #f6f9fc;
            --crm-soft: #eef3f8;
            --crm-text: #122033;
            --crm-muted: #5a6e84;
            --crm-faint: #8a9bb0;
            --crm-accent: #052f60;
            --crm-accent-2: #1d5fa8;
            --crm-accent-soft: #e2ecf8;
            --crm-action: #052f60;
            --crm-action-text: #ffffff;
            --crm-in: #ffffff;
            --crm-out: #dbe9fa;
            --crm-note-bg: #fff8eb;
            --crm-note-line: #e4c98a;
            --crm-live: #0d7a48;
            --crm-live-bg: #e2f3e9;
            --crm-warn: #9a5b00;
            --crm-warn-bg: #fcefd8;
            --crm-fail: #b42318;
            --crm-fail-bg: #fde7e4;
            --crm-sol: #6941c6;
            --crm-sol-bg: #f4f0fd;
            --crm-shadow: 0 1px 1px rgb(12 32 58 / 4%), 0 2px 6px rgb(12 32 58 / 4%);
            --crm-shadow-2: 0 1px 2px rgb(12 32 58 / 6%), 0 12px 32px rgb(12 32 58 / 12%);
            flex: 1 1 auto;
            height: 100%;
            min-height: 0;
            color: var(--crm-text);
            font-size: 13px;
            line-height: 1.45;
        }

        .dark .crm-inbox {
            --crm-line: rgb(51 65 85);
            --crm-line-strong: rgb(71 85 105);
            --crm-panel: rgb(15 23 42);
            --crm-raised: rgb(19 29 51);
            --crm-soft: rgb(23 34 56);
            --crm-text: rgb(238 242 247);
            --crm-muted: rgb(154 171 191);
            --crm-faint: rgb(107 125 147);
            --crm-accent: rgb(140 200 245);
            --crm-accent-2: rgb(140 200 245);
            --crm-accent-soft: rgb(16 48 79);
            --crm-action: #0b4a86;
            --crm-action-text: #ffffff;
            --crm-in: rgb(23 34 56);
            --crm-out: rgb(15 53 89);
            --crm-note-bg: rgb(68 48 16 / 45%);
            --crm-note-line: rgb(180 130 50);
            --crm-live: #86efac;
            --crm-live-bg: rgb(15 44 28);
            --crm-warn: #fcd34d;
            --crm-warn-bg: rgb(53 39 8);
            --crm-fail: #fda4af;
            --crm-fail-bg: rgb(58 19 22);
            --crm-sol: #c4b5fd;
            --crm-sol-bg: rgb(42 33 72 / 70%);
            --crm-shadow: none;
            --crm-shadow-2: 0 12px 40px rgb(0 0 0 / 45%);
        }

        .crm-inbox * { box-sizing: border-box; }
        .crm-inbox [x-cloak] { display: none !important; }
        .crm-inbox button { font: inherit; color: inherit; }
        .crm-inbox :focus-visible { outline: 2px solid var(--crm-accent-2); outline-offset: 2px; border-radius: 6px; }
        .crm-num { font-variant-numeric: tabular-nums; }

        .crm-kbd {
            display: inline-block;
            min-width: 18px;
            text-align: center;
            font-size: 10px;
            font-weight: 600;
            line-height: 15px;
            border: 1px solid var(--crm-line-strong);
            border-bottom-width: 2px;
            border-radius: 5px;
            padding: 0 4px;
            color: var(--crm-muted);
            background: var(--crm-panel);
        }

        .crm-kicker {
            margin: 0;
            font-size: 10.5px;
            font-weight: 600;
            letter-spacing: 0.09em;
            text-transform: uppercase;
            color: var(--crm-faint);
        }

        .crm-sr {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }

        .crm-board {
            height: 100%;
            display: grid;
            grid-template-columns: minmax(16rem, 19rem) minmax(0, 1fr) auto;
            gap: 10px;
            min-height: 0;
        }

        .crm-pane {
            position: relative;
            background: var(--crm-panel);
            border: 1px solid var(--crm-line);
            border-radius: 14px;
            box-shadow: var(--crm-shadow);
            min-height: 0;
            min-width: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /* Cola */
        .crm-queue-head { padding: 14px 14px 12px; display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; border-bottom: 1px solid var(--crm-line); flex: 0 0 auto; }
        .crm-queue-top { display: flex; align-items: flex-end; justify-content: space-between; gap: 10px; min-width: 0; }

        .crm-alerts { display: grid; justify-items: end; gap: 6px; }
        @keyframes crm-pulse {
            0% { box-shadow: 0 0 0 0 color-mix(in srgb, currentColor 45%, transparent); }
            70%, 100% { box-shadow: 0 0 0 6px transparent; }
        }
        .crm-arrived {
            display: block;
            width: 100%;
            padding: 8px 10px;
            border: 1px solid color-mix(in srgb, var(--crm-accent-2) 30%, var(--crm-line));
            border-radius: 10px;
            background: var(--crm-accent-soft);
            color: var(--crm-text);
            text-align: left;
            cursor: pointer;
            animation: crm-rise .18s ease-out;
        }
        .crm-arrived-title { display: block; font-size: 12px; font-weight: 700; }
        .crm-arrived-body { display: block; margin-top: 2px; font-size: 12.5px; white-space: pre-line; }


        .crm-search { position: relative; }
        .crm-search input {
            width: 100%;
            border: 1px solid var(--crm-line);
            background: var(--crm-raised);
            color: var(--crm-text);
            border-radius: 9px;
            padding: 8px 34px 8px 11px;
            font: inherit;
        }
        .crm-search input:focus { outline: 2px solid var(--crm-accent-2); outline-offset: 1px; }
        .crm-search .crm-kbd { position: absolute; right: 9px; top: 50%; transform: translateY(-50%); }

        .crm-list { flex: 1 1 auto; min-height: 0; overflow: auto; padding: 8px; display: flex; flex-direction: column; gap: 4px; }
        .crm-row {
            width: 100%;
            text-align: left;
            border: 1px solid transparent;
            background: transparent;
            border-radius: 11px;
            padding: 10px;
            display: grid;
            grid-template-columns: 38px minmax(0, 1fr) auto;
            gap: 3px 11px;
            cursor: pointer;
            transition: background .12s;
        }
        .crm-row:hover { background: var(--crm-raised); }
        .crm-row.is-selected { background: var(--crm-accent-soft); border-color: color-mix(in srgb, var(--crm-accent-2) 22%, transparent); }
        .crm-row .crm-ring { grid-row: span 3; }
        .crm-row-name { font-weight: 600; line-height: 1.3; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .crm-row-time { font-size: 11px; font-weight: 600; align-self: start; white-space: nowrap; color: var(--crm-faint); font-variant-numeric: tabular-nums; }
        .crm-row-last { grid-column: 2 / 4; color: var(--crm-muted); font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crm-row-tags { grid-column: 2 / 4; display: flex; gap: 5px; flex-wrap: wrap; }
        .crm-tag { display: inline-flex; align-items: center; border-radius: 6px; padding: 1px 7px; font-size: 11px; font-weight: 500; background: var(--crm-soft); color: var(--crm-muted); white-space: nowrap; }
        .crm-tag.is-mine { background: var(--crm-action); color: var(--crm-action-text); }
        .crm-tag.is-for { background: var(--crm-accent-soft); color: var(--crm-accent-2); }
        .crm-tag.is-live { background: var(--crm-live-bg); color: var(--crm-live); }
        .crm-more { border: 0; background: none; color: var(--crm-accent-2); font-weight: 600; padding: 8px 14px; cursor: pointer; text-align: left; flex: 0 0 auto; }
        .crm-list-foot { border-top: 1px solid var(--crm-line); padding: 9px 14px; font-size: 11px; color: var(--crm-faint); display: flex; gap: 12px; flex-wrap: wrap; flex: 0 0 auto; }
        .crm-empty { margin: auto; padding: 28px 18px; text-align: center; color: var(--crm-muted); font-size: 12.5px; max-width: 30rem; }

        /* Semáforo de espera */
        .is-ok { --crm-sla: var(--crm-faint); --crm-sla-bg: var(--crm-soft); }
        .is-warn { --crm-sla: var(--crm-warn); --crm-sla-bg: var(--crm-warn-bg); }
        .is-late { --crm-sla: var(--crm-fail); --crm-sla-bg: var(--crm-fail-bg); }
        .is-held { --crm-sla: var(--crm-live); --crm-sla-bg: var(--crm-live-bg); }
        .crm-row-time.is-warn, .crm-row-time.is-late, .crm-row-time.is-held { color: var(--crm-sla); }

        .crm-ring {
            --crm-p: 0;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            padding: 2.5px;
            background: conic-gradient(var(--crm-sla, var(--crm-faint)) calc(var(--crm-p) * 1%), var(--crm-line) 0);
        }
        .crm-ring > span {
            width: 100%;
            height: 100%;
            border-radius: 50%;
            display: grid;
            place-items: center;
            font-size: 11.5px;
            font-weight: 650;
            background: var(--crm-panel);
            color: var(--crm-accent-2);
            border: 2px solid var(--crm-panel);
        }
        .crm-ring.is-lg { width: 44px; height: 44px; flex: 0 0 auto; }
        .crm-ring.is-lg > span { font-size: 13px; }

        /* Conversación */
        .crm-progress {
            position: absolute;
            inset: 0 0 auto;
            height: 2px;
            z-index: 3;
            background: linear-gradient(90deg, transparent, var(--crm-accent-2), transparent) 0 0 / 40% 100% no-repeat;
            animation: crm-slide 1s linear infinite;
        }
        @keyframes crm-slide { from { background-position: -40% 0; } to { background-position: 140% 0; } }

        .crm-case-head { padding: 12px 16px; display: flex; align-items: center; gap: 13px; border-bottom: 1px solid var(--crm-line); flex: 0 0 auto; }
        .crm-case-who { min-width: 0; flex: 1 1 auto; display: grid; gap: 2px; }
        .crm-case-name { margin: 0; font-size: 16px; font-weight: 650; letter-spacing: -0.015em; line-height: 1.25; overflow-wrap: anywhere; }
        .crm-link {
            border: 0;
            background: none;
            padding: 0;
            color: var(--crm-accent-2);
            font-weight: 600;
            font-size: 12px;
            text-decoration: underline;
            text-decoration-color: color-mix(in srgb, currentColor 35%, transparent);
            text-underline-offset: 3px;
            cursor: pointer;
            white-space: nowrap;
        }
        .crm-link:hover { text-decoration-color: currentColor; }
        .crm-link.is-danger { color: var(--crm-fail); }
        .crm-link:disabled { opacity: .6; cursor: wait; }
        .crm-icon-btn {
            width: 34px;
            height: 34px;
            flex: 0 0 auto;
            border-radius: 9px;
            border: 1px solid var(--crm-line-strong);
            background: var(--crm-panel);
            display: grid;
            place-items: center;
            color: var(--crm-muted);
            cursor: pointer;
        }
        .crm-icon-btn:hover { color: var(--crm-text); background: var(--crm-raised); }
        .crm-icon-btn svg { width: 16px; height: 16px; }
        .crm-menu-wrap { position: relative; }
        .crm-menu {
            position: absolute;
            right: 0;
            top: 40px;
            z-index: 6;
            min-width: 240px;
            background: var(--crm-panel);
            border: 1px solid var(--crm-line-strong);
            border-radius: 12px;
            box-shadow: var(--crm-shadow-2);
            padding: 6px;
            display: grid;
        }
        .crm-menu { width: max-content; min-width: 15rem; max-width: min(19rem, calc(100vw - 32px)); }
        .crm-menu button { display: flex; align-items: flex-start; gap: 10px; width: 100%; text-align: left; background: none; border: 0; padding: 8px 10px; border-radius: 8px; cursor: pointer; }
        .crm-menu button:hover, .crm-menu button:focus-visible { background: var(--crm-raised); }
        .crm-menu svg { width: 16px; height: 16px; flex: 0 0 auto; margin-top: 1px; color: var(--crm-faint); }
        .crm-menu-text { display: grid; gap: 1px; min-width: 0; }
        .crm-menu-text > span { font-size: 13px; font-weight: 500; white-space: nowrap; }
        .crm-menu-text small { font-size: 11.5px; color: var(--crm-faint); }
        .crm-menu .is-danger, .crm-menu .is-danger svg { color: var(--crm-fail); }
        .crm-menu hr { border: 0; border-top: 1px solid var(--crm-line); margin: 4px 2px; }

        .crm-offline { display: flex; align-items: center; gap: 8px; padding: 7px 16px; background: var(--crm-warn-bg); color: var(--crm-warn); font-size: 12px; font-weight: 600; flex: 0 0 auto; }



        .crm-stream {
            flex: 1 1 auto;
            min-height: 0;
            overflow: auto;
            padding: 20px 18px;
            display: flex;
            flex-direction: column;
            gap: 3px;
            background:
                radial-gradient(circle at 1px 1px, color-mix(in srgb, var(--crm-text) 5%, transparent) 1px, transparent 0) 0 0 / 18px 18px,
                var(--crm-soft);
        }
        .crm-bubble {
            max-width: min(68%, 34rem);
            border-radius: 14px;
            padding: 7px 11px 5px;
            background: var(--crm-in);
            box-shadow: var(--crm-shadow);
            animation: crm-rise .18s ease-out;
        }
        @keyframes crm-rise { from { opacity: 0; transform: translateY(4px); } }
        .crm-bubble p { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 13.5px; color: var(--crm-text); }
        .crm-bubble.is-in { align-self: flex-start; border-bottom-left-radius: 5px; }
        .crm-bubble.is-out { align-self: flex-end; background: var(--crm-out); border-bottom-right-radius: 5px; }
        .crm-bubble.is-note { align-self: stretch; max-width: none; background: var(--crm-note-bg); border: 1px dashed var(--crm-note-line); box-shadow: none; }
        .crm-bubble.is-failed { outline: 1px solid var(--crm-fail); }
        .crm-bubble.is-first { margin-top: 10px; }
        .crm-by { display: block; font-size: 11px; font-weight: 650; margin-bottom: 1px; color: var(--crm-accent-2); }
        .crm-by.is-bot { color: var(--crm-muted); }
        .crm-bubble.is-note .crm-by { color: var(--crm-warn); }
        .crm-meta { display: flex; justify-content: flex-end; gap: 6px; align-items: center; color: var(--crm-faint); font-size: 10.5px; margin-top: 1px; font-variant-numeric: tabular-nums; }
        .crm-meta .is-failed { color: var(--crm-fail); font-weight: 600; }
        .crm-ticks { display: inline-flex; align-items: center; color: var(--crm-faint); line-height: 0; }
        .crm-ticks.is-read { color: #34b7f1; }
        .dark .crm-ticks.is-read { color: #53bdeb; }
        .crm-ticks-label { font-weight: 600; }
        .crm-ticks-label.is-read { color: #1a8fc9; }
        .dark .crm-ticks-label.is-read { color: #53bdeb; }
        .crm-retry { border: 0; background: none; padding: 0; color: var(--crm-fail); font-weight: 700; font-size: 11px; text-decoration: underline; cursor: pointer; }
        .crm-event { align-self: center; display: inline-flex; align-items: center; gap: 7px; color: var(--crm-muted); font-size: 11.5px; margin: 12px 0 2px; text-align: center; }
        .crm-event::before, .crm-event::after { content: ""; width: 28px; height: 1px; background: var(--crm-line-strong); flex: 0 0 auto; }
        .crm-stream-note { align-self: center; margin: 12px 0 0; color: var(--crm-muted); font-size: 12px; }

        /* Pie */
        .crm-foot { position: relative; border-top: 1px solid var(--crm-line); padding: 12px 16px; background: var(--crm-panel); display: grid; gap: 10px; flex: 0 0 auto; }
        .crm-decide { display: flex; align-items: center; gap: 10px 16px; flex-wrap: wrap; }
        .crm-hint { margin: 0; color: var(--crm-muted); font-size: 12px; flex: 1 1 200px; min-width: 0; }
        .crm-btn {
            border: 1px solid var(--crm-line-strong);
            background: var(--crm-panel);
            border-radius: 10px;
            padding: 8px 14px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            white-space: nowrap;
        }
        .crm-btn:active { transform: translateY(1px); }
        .crm-btn:disabled { opacity: .6; cursor: wait; }
        .crm-btn.is-primary {
            background: var(--crm-action);
            border-color: var(--crm-action);
            color: var(--crm-action-text);
            padding: 9px 16px 9px 18px;
            box-shadow: 0 1px 0 rgb(255 255 255 / 12%) inset, 0 4px 14px color-mix(in srgb, var(--crm-action) 28%, transparent);
        }
        .crm-btn.is-primary .crm-kbd { background: rgb(255 255 255 / 14%); color: var(--crm-action-text); border-color: rgb(255 255 255 / 30%); }
        .crm-btn.is-danger { background: var(--crm-fail); border-color: var(--crm-fail); color: #fff; }
        .dark .crm-btn.is-danger { color: rgb(15 23 42); }
        .crm-links { display: flex; gap: 16px; flex-wrap: wrap; }
        .crm-pass-list { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .crm-pass-list .crm-hint { flex: 0 0 auto; }
        .crm-spin { width: 12px; height: 12px; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: crm-spin .7s linear infinite; }
        @keyframes crm-spin { to { transform: rotate(360deg); } }

        .crm-quote-form { display: flex; flex-direction: column; gap: 8px; padding: 10px; border: 1px solid var(--crm-line-strong); border-radius: 12px; background: var(--crm-raised); }
        .crm-quote-grid { display: grid; grid-template-columns: 1.4fr .8fr .8fr; gap: 8px; }
        .crm-quote-form label { display: flex; flex-direction: column; gap: 4px; font-size: 11px; color: var(--crm-faint); }
        .crm-quote-form input, .crm-quote-form select { border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: inherit; border-radius: 8px; padding: 7px 8px; font: inherit; font-size: 13px; }
        .crm-quote-result { display: flex; justify-content: space-between; gap: 10px; align-items: center; flex-wrap: wrap; }
        .crm-quote-result b { font-size: 14px; }
        .crm-doc { display: inline-flex; margin-bottom: 4px; border-radius: 999px; padding: 1px 7px; font-size: 10px; letter-spacing: .04em; background: var(--crm-accent-soft); color: var(--crm-accent-2); }
        @media (max-width: 720px) { .crm-quote-grid { grid-template-columns: 1fr; } }
        .crm-compose {
            display: flex;
            gap: 6px;
            align-items: flex-end;
            border: 1px solid var(--crm-line-strong);
            background: var(--crm-raised);
            border-radius: 13px;
            padding: 5px 5px 5px 8px;
            transition: border-color .12s, box-shadow .12s;
        }
        .crm-compose:focus-within { border-color: var(--crm-accent-2); box-shadow: 0 0 0 3px color-mix(in srgb, var(--crm-accent-2) 16%, transparent); }
        .crm-compose textarea {
            flex: 1 1 auto;
            min-width: 0;
            min-height: 36px;
            max-height: 200px;
            resize: none;
            overflow-y: hidden;
            border: 0;
            background: none;
            color: var(--crm-text);
            padding: 8px 2px;
            font: inherit;
            font-size: 13.5px;
            line-height: 1.45;
            outline: none;
            box-shadow: none;
        }
        .crm-compose textarea:focus { outline: none; box-shadow: none; }
        .crm-note-btn { border: 0; background: none; color: var(--crm-muted); font-size: 12px; font-weight: 600; padding: 9px 8px; border-radius: 8px; cursor: pointer; white-space: nowrap; }
        .crm-note-btn:hover { background: var(--crm-note-bg); color: var(--crm-warn); }
        .crm-send {
            width: 36px;
            height: 36px;
            flex: 0 0 auto;
            border-radius: 10px;
            border: 0;
            background: var(--crm-action);
            color: var(--crm-action-text);
            display: grid;
            place-items: center;
            cursor: pointer;
        }
        .crm-send svg { width: 16px; height: 16px; }
        .crm-send:disabled, .crm-note-btn:disabled { opacity: .35; cursor: default; }
        .crm-compose-meta { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 11px; color: var(--crm-faint); }
        .crm-compose-meta > span { display: inline-flex; gap: 4px; align-items: center; flex-wrap: wrap; }

        /* Ficha */
        .crm-side { width: 18rem; transition: width .2s ease; }
        .crm-side.is-collapsed { width: 3rem; }
        .crm-side-head { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 11px 10px 11px 16px; border-bottom: 1px solid var(--crm-line); flex: 0 0 auto; }
        .crm-side.is-collapsed .crm-side-head { padding: 11px 6px; justify-content: center; }
        .crm-side.is-collapsed .crm-side-head .crm-kicker, .crm-side.is-collapsed .crm-side-body { display: none; }
        .crm-side-head svg { transition: transform .2s; }
        .crm-side.is-collapsed .crm-side-head svg { transform: rotate(180deg); }
        .crm-side-body { padding: 16px; display: grid; gap: 18px; overflow: auto; align-content: start; min-height: 0; }
        .crm-section { display: grid; gap: 8px; }

        /* Copiloto */
        .crm-sol { display: inline-flex; align-items: center; border-radius: 6px; padding: 1px 7px; font-size: 10.5px; font-weight: 650; letter-spacing: .02em; background: var(--crm-sol-bg); color: var(--crm-sol); white-space: nowrap; text-transform: none; }
        .crm-kicker .crm-sol { margin-right: 4px; }
        .crm-copilot-summary { margin: 0; font-size: 12.5px; line-height: 1.5; color: var(--crm-text); white-space: pre-line; }
        .crm-handoff-summary { margin: 0; display: grid; gap: 8px; }
        .crm-compose-end { display: inline-flex; align-items: center; gap: 12px; margin-left: auto; }
        .crm-btn.crm-finish { padding: 4px 12px; font-size: 12.5px; }
        .crm-handoff-block { display: grid; gap: 1px; }
        .crm-handoff-block dt { font-size: 10.5px; font-weight: 600; letter-spacing: .02em; text-transform: uppercase; color: var(--crm-muted); }
        .crm-handoff-block dd { margin: 0; font-size: 12.5px; line-height: 1.45; color: var(--crm-text); white-space: pre-line; }
        .crm-handoff-block.is-motivo_derivacion dd, .crm-handoff-block.is-siguiente_paso dd { font-weight: 600; }
        .crm-facts { margin: 0; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 6px 12px; font-size: 12px; }
        .crm-facts dt { color: var(--crm-muted); }
        .crm-facts dd { margin: 0; min-width: 0; overflow-wrap: anywhere; }
        .crm-facts dd { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: baseline; gap: 2px 8px; text-align: right; }
        .crm-fact-value { font-weight: 600; font-variant-numeric: tabular-nums; }
        .crm-facts dd.is-missing { color: var(--crm-faint); font-style: italic; }
        .crm-src { border: 0; background: none; padding: 0; font-size: 10.5px; color: var(--crm-accent-2); text-decoration: underline; text-decoration-color: color-mix(in srgb, currentColor 35%, transparent); text-underline-offset: 2px; cursor: pointer; white-space: nowrap; }
        .crm-src.is-static { color: var(--crm-faint); text-decoration: none; cursor: default; }
        .crm-bubble.is-flash { animation: crm-flash 1.6s ease-out; }
        @keyframes crm-flash { 0%, 35% { box-shadow: 0 0 0 3px var(--crm-sol); } 100% { box-shadow: 0 0 0 3px transparent; } }
        .crm-suggest { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; border: 1px solid color-mix(in srgb, var(--crm-sol) 30%, transparent); background: var(--crm-sol-bg); border-radius: 12px; padding: 8px 10px; }
        .crm-suggest-text { flex: 1 1 220px; min-width: 0; display: grid; gap: 1px; }
        .crm-suggest-text b { font-size: 13px; font-weight: 650; }
        .crm-suggest-text span { font-size: 11.5px; color: var(--crm-muted); }
        .crm-suggest-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }

        /* Carriles */
        .crm-lane { display: flex; flex-direction: column; gap: 4px; }
        .crm-lane + .crm-lane { margin-top: 8px; }
        .crm-lane-head { display: flex; align-items: center; gap: 6px; padding: 4px 6px 2px; position: sticky; top: -8px; z-index: 1; background: var(--crm-panel); }
        .crm-lane-label { flex: 1 1 auto; font-size: 10.5px; font-weight: 650; letter-spacing: .08em; text-transform: uppercase; color: var(--crm-muted); }
        .crm-lane-n { font-size: 11px; font-weight: 650; border-radius: 999px; padding: 0 7px; background: var(--crm-soft); color: var(--crm-muted); }
        .crm-lane-n.is-hot { background: var(--crm-action); color: var(--crm-action-text); }
        .crm-lane-late { font-size: 10.5px; font-weight: 650; border-radius: 999px; padding: 0 7px; background: var(--crm-fail-bg); color: var(--crm-fail); }
        .crm-timeline { list-style: none; margin: 0; padding: 0; display: grid; }
        .crm-timeline li { display: grid; grid-template-columns: 12px minmax(0, 1fr) auto; gap: 10px; position: relative; padding-bottom: 12px; font-size: 12px; }
        .crm-timeline li::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: var(--crm-line-strong); margin-top: 5px; margin-left: 2px; }
        .crm-timeline li:not(:last-child)::after { content: ""; position: absolute; left: 5px; top: 15px; bottom: 0; width: 1px; background: var(--crm-line); }
        .crm-timeline li:last-child::before { background: var(--crm-accent-2); box-shadow: 0 0 0 3px var(--crm-accent-soft); }
        .crm-timeline-label { min-width: 0; overflow-wrap: anywhere; }
        .crm-timeline time { color: var(--crm-faint); font-size: 11px; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .crm-skeleton { display: grid; gap: 8px; }
        .crm-skeleton i { display: block; height: 11px; border-radius: 6px; background: linear-gradient(90deg, var(--crm-soft) 0%, var(--crm-raised) 50%, var(--crm-soft) 100%) 0 0 / 200% 100%; animation: crm-shimmer 1.1s linear infinite; }
        @keyframes crm-shimmer { to { background-position: -200% 0; } }

        /* Confirmación */
        .crm-scrim { position: fixed; inset: 0; z-index: 50; background: rgb(8 15 30 / 42%); backdrop-filter: blur(3px); display: grid; place-items: center; padding: 16px; }
        .crm-dialog { background: var(--crm-panel); color: var(--crm-text); border: 1px solid var(--crm-line); border-radius: 16px; max-width: 26rem; width: 100%; padding: 22px; display: grid; gap: 12px; box-shadow: var(--crm-shadow-2); }
        .crm-dialog-icon { width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center; background: var(--crm-accent-soft); color: var(--crm-accent-2); }
        .crm-dialog-icon.is-danger { background: var(--crm-fail-bg); color: var(--crm-fail); }
        .crm-dialog h3 { margin: 0; font-size: 16px; font-weight: 650; letter-spacing: -0.01em; }
        .crm-dialog p { margin: 0; color: var(--crm-muted); line-height: 1.55; }
        .crm-dialog-actions { display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap; margin-top: 4px; }
        .crm-dialog { max-height: calc(100vh - 2rem); overflow-y: auto; }
        .crm-filing { display: grid; gap: 8px; padding: 10px 12px; border: 1px solid var(--crm-line); border-radius: 12px; background: var(--crm-soft); font-size: 13px; }
        .crm-filing-files { margin: 0; padding-left: 18px; display: grid; gap: 2px; max-height: 7rem; overflow-y: auto; }
        .crm-filing-files li { overflow-wrap: anywhere; }
        .crm-filing-pick { display: grid; gap: 6px; }
        .crm-filing-pick input { border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: inherit; border-radius: 8px; padding: 7px 8px; font: inherit; font-size: 13px; }
        .crm-filing-list { display: grid; gap: 4px; max-height: 12rem; overflow-y: auto; }
        .crm-filing-list button { display: grid; gap: 1px; text-align: start; border: 1px solid var(--crm-line); background: var(--crm-panel); color: var(--crm-text); border-radius: 8px; padding: 6px 9px; cursor: pointer; font: inherit; }
        .crm-filing-list button:hover, .crm-filing-list button:focus-visible { border-color: var(--crm-accent-2); }
        .crm-filing-list b { font-size: 12.5px; }
        .crm-filing-list small { font-size: 11.5px; color: var(--crm-muted); }
        .crm-filing-list em { font-style: normal; font-size: 11px; color: var(--crm-accent-2); }
        .crm-filing-choice { display: flex; gap: 10px; align-items: center; justify-content: space-between; padding: 7px 9px; border-radius: 8px; background: var(--crm-accent-soft); font-weight: 600; }
        .crm-filing-error { color: var(--crm-fail) !important; }

        /* Propuesta D: cola */
        .crm-q-title { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; min-width: 0; }
        .crm-q-title h2 { margin: 0; font-size: 15px; font-weight: 650; letter-spacing: -0.01em; }
        .crm-live { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 600; color: var(--crm-live); }
        .crm-live i { width: 6px; height: 6px; border-radius: 50%; background: currentColor; animation: crm-pulse 2.4s infinite; }
        .crm-queue-top { align-items: center; }
        .crm-alerts { display: flex; align-items: center; }
        .crm-bell { width: 30px; height: 30px; border-radius: 9px; display: grid; place-items: center; border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: var(--crm-faint); cursor: pointer; }
        .crm-bell svg { width: 16px; height: 16px; }
        .crm-bell:hover { color: var(--crm-accent-2); }
        .crm-bell.is-on { border-color: transparent; background: var(--crm-live-bg); color: var(--crm-live); cursor: default; }
        .crm-bell.is-blocked { cursor: help; color: var(--crm-fail); }
        .crm-sum { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
        .crm-sum-btn { display: grid; gap: 0; text-align: left; border: 1px solid var(--crm-line); background: var(--crm-panel); border-radius: 10px; padding: 6px 9px; cursor: pointer; line-height: 1.15; transition: background .12s, border-color .12s; }
        .crm-sum-btn b { font-size: 18px; font-weight: 650; letter-spacing: -0.02em; }
        .crm-sum-btn small { font-size: 10.5px; color: var(--crm-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crm-sum-btn:hover { background: var(--crm-raised); }
        .crm-sum-btn.is-hot b { color: var(--crm-warn); }
        .crm-sum-btn[aria-pressed="true"] { border-color: var(--crm-accent-2); background: var(--crm-accent-soft); }
        .crm-lane.is-empty .crm-lane-head { position: static; }
        .crm-lane-dot { width: 7px; height: 7px; border-radius: 50%; flex: 0 0 auto; background: var(--crm-line-strong); }
        .crm-lane-dot.is-hot { background: var(--crm-warn); }
        .crm-lane-dot.is-warm { background: var(--crm-accent-2); }
        .crm-lane-dot.is-calm { background: var(--crm-live); }
        .crm-lane-empty { font-size: 11px; color: var(--crm-faint); }
        .crm-lane.is-empty .crm-lane-label { color: var(--crm-faint); }
        .crm-row { grid-template-columns: 36px minmax(0, 1fr) auto; }
        .crm-row .crm-av { grid-row: span 3; }
        .crm-row.is-unread .crm-row-name, .crm-row.is-unread .crm-row-last { color: var(--crm-text); font-weight: 650; }
        .crm-av { position: relative; width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; font-size: 11.5px; font-weight: 650; color: var(--crm-sla, var(--crm-accent-2)); background: var(--crm-panel); box-shadow: inset 0 0 0 2px var(--crm-sla, var(--crm-line-strong)); flex: 0 0 auto; }
        .crm-av.is-ok { --crm-sla: var(--crm-accent-2); }
        .crm-av.is-quiet { --crm-sla: var(--crm-line-strong); color: var(--crm-muted); background: var(--crm-soft); }
        .crm-av.is-lg { width: 40px; height: 40px; font-size: 12.5px; }
        .crm-av-badge { position: absolute; right: -4px; bottom: -4px; width: 17px; height: 17px; border-radius: 50%; display: grid; place-items: center; font-size: 10px; font-weight: 800; font-style: normal; background: var(--crm-panel); color: var(--crm-muted); box-shadow: 0 0 0 2px var(--crm-panel), inset 0 0 0 1px var(--crm-line-strong); }
        .crm-av-badge svg { width: 10px; height: 10px; }
        .crm-av-badge.is-for { color: var(--crm-accent-2); }
        .crm-av-badge.is-late { background: var(--crm-fail); color: #fff; box-shadow: 0 0 0 2px var(--crm-panel); }
        .crm-row.is-selected .crm-av-badge { box-shadow: 0 0 0 2px var(--crm-accent-soft), inset 0 0 0 1px var(--crm-line-strong); }
        .crm-row-draft { color: var(--crm-warn); font-weight: 600; }
        .crm-ticks { color: var(--crm-accent-2); font-size: 10.5px; letter-spacing: -2px; margin-right: 3px; }
        .crm-tag.is-doc { background: var(--crm-accent-soft); color: var(--crm-accent-2); font-variant-numeric: tabular-nums; }
        .crm-tag.is-area { background: none; padding: 0; color: var(--crm-faint); }
        .crm-row-quiet { font-size: 11px; color: var(--crm-faint); white-space: nowrap; }
        .crm-new { font-size: 10.5px; font-weight: 700; color: var(--crm-action-text); background: var(--crm-action); border-radius: 999px; padding: 0 7px; }
        .crm-row-sla { grid-column: 2 / 4; height: 3px; border-radius: 2px; background: var(--crm-soft); overflow: hidden; margin-top: 3px; }
        .crm-row-sla i { display: block; height: 100%; background: var(--crm-sla, var(--crm-line-strong)); transition: width 1s linear; }
        .crm-row-sla i.is-ok { background: var(--crm-line-strong); }
        .crm-q-hint { margin: 10px 8px 0; font-size: 12px; color: var(--crm-faint); line-height: 1.5; }
        .crm-q-hint b { color: var(--crm-muted); font-weight: 600; }

        /* Propuesta D: encabezado del caso */
        .crm-case-head { padding: 10px 14px; gap: 12px; }
        .crm-case-chips { display: flex; flex-wrap: wrap; align-items: center; gap: 5px 6px; margin-top: 3px; }
        .crm-chip-state { display: inline-flex; align-items: center; gap: 6px; font-size: 11.5px; font-weight: 600; border-radius: 999px; padding: 2px 9px 2px 8px; color: var(--crm-sla, var(--crm-muted)); background: var(--crm-sla-bg, var(--crm-soft)); white-space: nowrap; }
        .crm-chip-state i { width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
        .crm-chip-state.is-mine, .crm-chip-state.is-live { color: var(--crm-live); background: var(--crm-live-bg); }
        .crm-chip-state.is-for { color: var(--crm-accent-2); background: var(--crm-accent-soft); }
        .crm-chip-soft { font-size: 11.5px; border-radius: 999px; padding: 2px 9px; background: var(--crm-soft); color: var(--crm-muted); white-space: nowrap; }
        .crm-pop-wrap { position: relative; display: inline-flex; min-width: 0; }
        .crm-chip-sol { display: inline-flex; align-items: center; gap: 6px; font-size: 11.5px; border: 0; border-radius: 999px; padding: 2px 9px 2px 3px; background: var(--crm-sol-bg); color: var(--crm-text); cursor: help; white-space: nowrap; max-width: 22rem; overflow: hidden; text-overflow: ellipsis; }
        .crm-sol-k { display: inline-flex; align-items: center; border-radius: 999px; padding: 1px 7px; font-size: 10.5px; font-weight: 700; background: var(--crm-sol); color: var(--crm-panel); white-space: nowrap; }
        .crm-pop { position: absolute; top: calc(100% + 6px); left: 0; z-index: 30; width: min(22rem, 80vw); display: grid; gap: 3px; padding: 12px; border-radius: 12px; background: var(--crm-panel); border: 1px solid var(--crm-line); box-shadow: var(--crm-shadow-2); font-size: 12.5px; color: var(--crm-text); white-space: normal; }
        .crm-pop b { font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; color: var(--crm-faint); font-weight: 650; margin-top: 4px; }
        .crm-pop b:first-child { margin-top: 0; }
        .crm-case-phone { font-size: 12px; color: var(--crm-muted); margin-left: 2px; }

        /* Propuesta D: hilo */
        .crm-event.is-start { margin: 4px 0 2px; }
        .crm-event.is-start .crm-link { font-size: 11.5px; }
        .crm-day { align-self: center; margin: 14px 0 4px; font-size: 11px; font-weight: 600; color: var(--crm-muted); background: var(--crm-panel); border: 1px solid var(--crm-line); border-radius: 999px; padding: 1px 10px; position: sticky; top: 0; z-index: 1; }
        .crm-card-event { align-self: center; display: grid; gap: 3px; justify-items: center; text-align: center; max-width: 30rem; margin: 8px 0; padding: 8px 12px; border-radius: 12px; background: var(--crm-sol-bg); font-size: 12.5px; }
        .crm-card-event-sub { color: var(--crm-muted); font-size: 12px; }
        .crm-bubble.is-bot { background: var(--crm-soft); }
        .crm-bubble.is-card { padding: 0; overflow: hidden; width: min(21rem, 80%); }
        .crm-qcard-head { display: flex; align-items: center; gap: 8px; padding: 10px 12px 8px; border-bottom: 1px solid color-mix(in srgb, var(--crm-accent-2) 22%, transparent); }
        .crm-qcard-head .crm-doc { margin: 0; background: var(--crm-fail-bg); color: var(--crm-fail); font-weight: 700; }
        .crm-qcard-head b { font-size: 13.5px; }
        .crm-qcard-body { margin: 0; padding: 8px 12px 0; display: grid; grid-template-columns: auto 1fr; gap: 2px 12px; font-size: 12.5px; }
        .crm-qcard-body dt { color: var(--crm-muted); }
        .crm-qcard-body dd { margin: 0; text-align: right; }
        .crm-qcard-total { display: flex; justify-content: space-between; align-items: baseline; padding: 6px 12px 0; }
        .crm-qcard-total b { font-size: 18px; font-weight: 650; letter-spacing: -0.02em; }
        .crm-qcard-total span { font-size: 11.5px; color: var(--crm-muted); }
        .crm-bubble.is-card .crm-meta { padding: 0 12px 6px; }
        .crm-qcard-action { display: block; width: 100%; border: 0; border-top: 1px solid color-mix(in srgb, var(--crm-accent-2) 22%, transparent); background: none; padding: 8px; font-size: 12.5px; font-weight: 600; color: var(--crm-accent-2); cursor: pointer; }
        .crm-qcard-action:hover { background: color-mix(in srgb, var(--crm-accent-2) 8%, transparent); }

        /* Propuesta D: cuadro de respuesta */
        .crm-quote-top { display: flex; align-items: center; gap: 10px; }
        .crm-quote-top b { font-size: 13px; }
        .crm-quote-top .crm-hint { flex: 1 1 auto; }
        .crm-icon-btn.is-sm { width: 26px; height: 26px; }
        .crm-icon-btn.is-sm svg { width: 13px; height: 13px; }
        .crm-quote-grid { grid-template-columns: minmax(8rem, 1.5fr) minmax(5rem, .9fr) minmax(6rem, .9fr) auto; align-items: end; }
        .crm-cov { grid-column: 1 / -1; margin: 0; padding: 0; border: 0; min-width: 0; }
        .crm-cov legend { padding: 0; margin-bottom: 4px; font-size: 11px; color: var(--crm-faint); }
        .crm-cov-list { display: flex; flex-wrap: wrap; gap: 6px; }
        .crm-quote-form .crm-cov-chip { position: relative; flex-direction: row; display: inline-flex; cursor: pointer; }
        .crm-quote-form .crm-cov-chip input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
        .crm-cov-chip span { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: var(--crm-text); border-radius: 999px; padding: 5px 11px; font-size: 12.5px; font-weight: 600; font-variant-numeric: tabular-nums; transition: background .12s, border-color .12s, color .12s; }
        .crm-cov-chip:hover span { border-color: var(--crm-accent); }
        .crm-cov-chip input:checked + span { background: var(--crm-action); border-color: var(--crm-action); color: var(--crm-action-text); }
        .crm-cov-chip input:checked + span::before { content: '✓'; font-size: 11px; }
        .crm-cov-chip input:focus-visible + span { outline: 2px solid var(--crm-accent); outline-offset: 2px; }
        .crm-cov-all { border: 1px dashed var(--crm-line-strong); background: none; color: var(--crm-accent); border-radius: 999px; padding: 5px 11px; font-size: 12.5px; font-weight: 600; cursor: pointer; }
        .crm-cov-all:hover { background: var(--crm-soft); }
        .crm-compose { position: relative; flex-direction: column; align-items: stretch; gap: 2px; padding: 4px 6px 6px; }
        .crm-compose textarea { padding: 8px 6px 4px; }
        .crm-compose-bar { display: flex; align-items: center; gap: 2px; }
        .crm-tool { display: inline-flex; align-items: center; gap: 6px; border: 0; background: none; color: var(--crm-muted); font-size: 12px; font-weight: 600; padding: 6px 8px; border-radius: 8px; cursor: pointer; white-space: nowrap; }
        .crm-tool svg { width: 14px; height: 14px; }
        .crm-tool:hover { background: var(--crm-soft); color: var(--crm-text); }
        .crm-tool .crm-kbd { margin-left: 2px; }
        .crm-compose-bar .crm-send { margin-left: auto; }
        .crm-qr-pop { position: absolute; left: 6px; bottom: calc(100% + 6px); z-index: 30; width: min(26rem, calc(100% - 12px)); max-height: 20rem; overflow-y: auto; display: grid; gap: 2px; padding: 6px; border-radius: 12px; background: var(--crm-panel); border: 1px solid var(--crm-line); box-shadow: var(--crm-shadow-2); }
        .crm-qr-item { display: grid; gap: 1px; text-align: left; border: 0; background: none; padding: 7px 9px; border-radius: 8px; cursor: pointer; }
        .crm-qr-item b { font-size: 12.5px; }
        .crm-qr-item span { font-size: 11.5px; color: var(--crm-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crm-qr-item[aria-selected="true"] { background: var(--crm-accent-soft); }
        .crm-qr-none { margin: 6px 9px; font-size: 12px; color: var(--crm-muted); }
        .crm-qr-help { margin: 4px 9px 2px; font-size: 10.5px; color: var(--crm-faint); display: flex; gap: 4px; align-items: center; flex-wrap: wrap; }

        /* Propuesta D: panel del cliente */
        .crm-side { width: 20rem; }
        .crm-id { align-items: flex-start; gap: 10px; padding: 12px 10px 12px 14px; }
        .crm-id-text { min-width: 0; flex: 1 1 auto; display: grid; gap: 1px; }
        .crm-id-name { font-size: 14px; font-weight: 650; letter-spacing: -0.01em; line-height: 1.3; overflow-wrap: anywhere; }
        .crm-id-phone { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; color: var(--crm-muted); }
        .crm-copy { width: 22px; height: 22px; border: 0; background: none; border-radius: 6px; display: grid; place-items: center; color: var(--crm-faint); cursor: pointer; }
        .crm-copy:hover { background: var(--crm-soft); color: var(--crm-text); }
        .crm-copy svg { width: 12px; height: 12px; }
        .crm-id-meta { font-size: 11.5px; color: var(--crm-faint); }
        .crm-side.is-collapsed .crm-id .crm-av, .crm-side.is-collapsed .crm-id-text { display: none; }
        .crm-h { margin: 0; display: flex; align-items: center; gap: 8px; font-size: 10.5px; font-weight: 650; letter-spacing: .08em; text-transform: uppercase; color: var(--crm-faint); }
        .crm-h .crm-sol-k { letter-spacing: .02em; text-transform: none; }
        .crm-need { margin: 0; font-size: 13px; line-height: 1.5; color: var(--crm-text); }
        .crm-copilot-summary { color: var(--crm-muted); font-size: 12px; }
        .crm-copilot-note { margin: 0; font-size: 12px; color: var(--crm-muted); line-height: 1.5; }
        .crm-copilot-note span { font-weight: 650; color: var(--crm-faint); margin-right: 2px; }
        .crm-prog { flex: 1 1 auto; max-width: 5rem; height: 4px; border-radius: 2px; background: var(--crm-soft); overflow: hidden; margin-left: auto; }
        .crm-prog i { display: block; height: 100%; background: var(--crm-live); transition: width .3s ease; }
        .crm-prog-n { letter-spacing: 0; text-transform: none; font-weight: 600; color: var(--crm-muted); }
        .crm-facts { grid-template-columns: 4.5rem minmax(0, 1fr); gap: 9px 10px; }
        .crm-facts dd { flex-direction: column; align-items: flex-end; gap: 0; }
        .crm-fact-value { font-weight: 600; color: var(--crm-text); }
        .crm-facts dd.is-missing { flex-direction: row; justify-content: flex-end; align-items: center; gap: 8px; font-style: normal; }
        .crm-facts dd.is-missing > span { color: var(--crm-warn); font-weight: 600; }
        .crm-ask { border: 1px solid var(--crm-line-strong); background: var(--crm-panel); border-radius: 7px; padding: 1px 8px; font-size: 11.5px; font-weight: 600; cursor: pointer; }
        .crm-ask:hover { border-color: var(--crm-accent-2); color: var(--crm-accent-2); }
        .crm-btn.is-block { width: 100%; justify-content: center; }
        .crm-ficha { display: flex; gap: 10px; align-items: flex-start; border: 1px dashed var(--crm-line-strong); border-radius: 11px; padding: 10px 12px; font-size: 12px; color: var(--crm-muted); }
        .crm-ficha b { display: block; font-size: 13px; color: var(--crm-text); margin-bottom: 1px; }
        .crm-ficha-ico { width: 24px; height: 24px; border-radius: 7px; flex: 0 0 auto; display: grid; place-items: center; font-weight: 700; background: var(--crm-soft); color: var(--crm-muted); }
        .crm-ficha.is-match { border-style: solid; border-color: color-mix(in srgb, var(--crm-live) 35%, transparent); background: var(--crm-live-bg); }
        .crm-ficha.is-match .crm-ficha-ico { background: var(--crm-panel); color: var(--crm-live); }
        .crm-props { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
        .crm-props li { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 8px; align-items: center; padding: 6px 8px; border-radius: 9px; font-size: 12px; }
        .crm-props li.is-current { background: var(--crm-raised); }
        .crm-props b { font-weight: 650; white-space: nowrap; }
        .crm-prop-text { min-width: 0; color: var(--crm-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .crm-who { font-size: 10.5px; font-weight: 650; border-radius: 6px; padding: 0 6px; white-space: nowrap; }
        .crm-who.is-sol { background: var(--crm-sol-bg); color: var(--crm-sol); }
        .crm-who.is-team { background: var(--crm-accent-soft); color: var(--crm-accent-2); }
        .crm-acc { display: flex; align-items: center; gap: 8px; width: 100%; border: 0; border-top: 1px solid var(--crm-line); background: none; padding: 12px 0 0; cursor: pointer; font-size: 10.5px; font-weight: 650; letter-spacing: .08em; text-transform: uppercase; color: var(--crm-faint); text-align: left; }
        .crm-acc span { letter-spacing: 0; text-transform: none; font-weight: 400; }
        .crm-acc svg { width: 12px; height: 12px; margin-left: auto; transition: transform .15s; }
        .crm-acc svg.is-open { transform: rotate(90deg); }

        @media (max-width: 1100px) {
            .crm-inbox { height: auto; min-height: 0; }
            .crm-board { height: auto; grid-template-columns: minmax(0, 1fr); }
            .crm-pane { min-height: 22rem; }
            .crm-list { max-height: 22rem; }
            .crm-board.has-case .crm-talk { order: -1; min-height: 70dvh; }
            .crm-side, .crm-side.is-collapsed { width: auto; min-height: 0; }
            .crm-side.is-collapsed .crm-side-body { display: grid; }
            .crm-side-head .crm-icon-btn { display: none; }
            .crm-list-foot { display: none; }
            .crm-bubble { max-width: 88%; }
        }

        @media (prefers-reduced-motion: reduce) {
            .crm-inbox *, .crm-inbox *::before { animation: none !important; transition: none !important; }
        }

        /* Volumen: presencia, siguiente caso, salud de WhatsApp, relevos, recordatorios, biblioteca, ficha 360 */
        .crm-ops { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .crm-presence { position: relative; }
        .crm-myday { border-top: 1px solid var(--crm-line); margin-top: 4px; padding: 8px 10px 4px; display: grid; gap: 6px; font-size: 12px; }
        .crm-myday strong { font-size: 12px; }
        .crm-myday small { color: var(--crm-faint); font-size: 11px; }
        .crm-myday dl { margin: 0; display: grid; grid-template-columns: 1fr auto 1fr auto; gap: 3px 8px; }
        .crm-myday dt { color: var(--crm-faint); }
        .crm-myday dd { margin: 0; text-align: right; font-weight: 700; font-variant-numeric: tabular-nums; }
        .crm-presence-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--crm-line); background: var(--crm-panel); color: var(--crm-text); border-radius: 999px; padding: 3px 10px 3px 8px; font-size: 11.5px; font-weight: 600; cursor: pointer; }
        .crm-presence-btn i { width: 8px; height: 8px; border-radius: 50%; background: var(--crm-faint); }
        .crm-presence-btn.is-available i { background: var(--crm-live); }
        .crm-presence-btn.is-busy i { background: var(--crm-warn); }
        .crm-presence-btn.is-away i { background: var(--crm-fail); }
        .crm-next { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; min-width: 0; }
        .crm-next .crm-btn { flex: 1 1 100%; min-width: 0; justify-content: center; }
        .crm-load { font-size: 11px; color: var(--crm-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
        .crm-load.is-full { color: var(--crm-fail); font-weight: 650; }
        .crm-health { display: flex; gap: 8px; align-items: flex-start; padding: 8px 10px; border-radius: 10px; background: var(--crm-fail-bg); color: var(--crm-fail); font-size: 12px; line-height: 1.45; }
        .crm-health b { display: block; font-size: 12.5px; }
        .crm-tag.is-follow { background: var(--crm-sol-bg); color: var(--crm-sol); }
        .crm-tag.is-follow.is-due { background: var(--crm-warn-bg); color: var(--crm-warn); font-weight: 650; }
        .crm-tag.is-stale { background: var(--crm-fail-bg); color: var(--crm-fail); font-weight: 650; }
        /* Etiquetas del catálogo (SUPERADMIN): color sólido con texto blanco, se lee igual en claro y oscuro. */
        .crm-label { display: inline-flex; align-items: center; max-width: 11rem; border-radius: 999px; padding: 1px 8px; font-size: 11px; font-weight: 600; line-height: 16px; color: #fff; background: var(--crm-label, #4b5563); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crm-labels-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; }
        .crm-labels-bar > small { font-size: 11px; color: var(--crm-faint); margin-right: 2px; }
        .crm-label-filter { border: 0; cursor: pointer; opacity: .55; transition: opacity .12s, box-shadow .12s; }
        .crm-label-filter:hover, .crm-label-filter:focus-visible { opacity: .85; }
        .crm-label-filter[aria-pressed='true'] { opacity: 1; box-shadow: 0 0 0 2px var(--crm-panel), 0 0 0 4px var(--crm-label, #4b5563); }
        .crm-label-filter b { font-weight: 700; margin-left: 4px; opacity: .85; }
        .crm-label-add { display: inline-flex; align-items: center; gap: 4px; border: 1px dashed var(--crm-line); background: none; color: var(--crm-muted); border-radius: 999px; padding: 1px 9px; font-size: 11.5px; cursor: pointer; white-space: nowrap; }
        .crm-label-add:hover, .crm-label-add:focus-visible { border-style: solid; color: var(--crm-ink, inherit); }
        .crm-label-menu { left: 0; right: auto; top: calc(100% + 6px); z-index: 30; max-height: 19rem; overflow-y: auto; }
        .crm-label-menu button { align-items: center; }
        .crm-label-menu button:disabled { opacity: .45; cursor: not-allowed; }
        .crm-label-menu .crm-label-check { width: 16px; height: 16px; flex: 0 0 16px; border-radius: 4px; border: 1.5px solid var(--crm-line); display: grid; place-items: center; color: #fff; }
        .crm-label-menu button[aria-checked='true'] .crm-label-check { background: var(--crm-label, #4b5563); border-color: var(--crm-label, #4b5563); }
        .crm-label-menu small { display: block; padding: 4px 10px 6px; color: var(--crm-faint); font-size: 11px; }
        .crm-relay { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 16px; border-top: 1px solid var(--crm-line); background: var(--crm-raised); }
        .crm-relay .crm-hint { flex: 1 1 14rem; }
        .crm-fd-form { max-height: 60vh; overflow: auto; }
        .crm-fd-field { display: grid; gap: 6px; }
        .crm-fd-label { font-size: 12px; font-weight: 700; color: var(--crm-text); display: flex; gap: 6px; align-items: baseline; flex-wrap: wrap; }
        .crm-fd-label i { color: var(--crm-fail); font-style: normal; }
        .crm-fd-form textarea { width: 100%; border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: inherit; border-radius: 8px; padding: 8px; font: inherit; font-size: 13px; resize: vertical; min-height: 6rem; }
        .crm-fd-file { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; cursor: pointer; }
        .crm-fd-file input { margin-top: 3px; }
        .crm-fd-preview { border-left: 3px solid var(--crm-live); background: var(--crm-panel); border-radius: 8px; padding: 8px 10px; }
        .crm-fd-preview p { margin: 4px 0 0; font-size: 13px; }
        .crm-fd-actions { justify-content: flex-end; }
        .crm-follow-form { display: grid; gap: 8px; padding: 10px; border: 1px solid var(--crm-line-strong); border-radius: 12px; background: var(--crm-raised); }
        .crm-follow-presets { display: flex; flex-wrap: wrap; gap: 6px; }
        .crm-follow-form input { border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: inherit; border-radius: 8px; padding: 6px 8px; font: inherit; font-size: 13px; }
        .crm-follow-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .crm-follow-row input[type=text] { flex: 1 1 12rem; }
        .crm-foot.is-dragging { outline: 2px dashed var(--crm-accent-2); outline-offset: -6px; }
        .crm-drop-hint { position: absolute; inset: 6px; z-index: 30; display: grid; place-items: center; border-radius: 12px; background: color-mix(in srgb, var(--crm-panel) 88%, transparent); color: var(--crm-accent-2); font-weight: 700; font-size: 14px; pointer-events: none; }
        .crm-attach { display: grid; gap: 8px; padding: 10px 12px; border: 1px solid var(--crm-line-strong); border-radius: 12px; background: var(--crm-soft); }
        .crm-attach.is-error { border-color: var(--crm-fail); background: var(--crm-fail-bg); }
        .crm-attach-row { display: flex; gap: 10px; align-items: center; min-width: 0; }
        .crm-attach-thumb { flex: none; width: 44px; height: 44px; border-radius: 8px; object-fit: cover; background: var(--crm-panel); }
        .crm-attach-name { flex: 1; min-width: 0; display: grid; }
        .crm-attach-name b { font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .crm-attach-bar { height: 4px; border-radius: 999px; background: var(--crm-line); overflow: hidden; }
        .crm-attach-bar span { display: block; height: 100%; background: var(--crm-accent-2); transition: width .2s ease; }
        .crm-attach-error { margin: 0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; color: var(--crm-fail); font-size: 13px; }
        .crm-attach-send { display: flex; gap: 8px; align-items: center; }
        .crm-attach-send input { flex: 1; min-width: 0; border: 1px solid var(--crm-line); border-radius: 8px; padding: 7px 10px; background: var(--crm-panel); color: var(--crm-text); font-size: 13px; }
        .crm-attach-help { margin: 0; font-size: 11px; }
        @media (max-width: 720px) { .crm-attach-send { flex-direction: column; align-items: stretch; } }
        .crm-doc-pop { position: absolute; left: 6px; right: 6px; bottom: calc(100% + 6px); z-index: 20; max-height: 18rem; overflow: auto; background: var(--crm-panel); border: 1px solid var(--crm-line-strong); border-radius: 12px; box-shadow: var(--crm-shadow-2, var(--crm-shadow)); padding: 6px; display: grid; gap: 2px; }
        .crm-doc-item { display: grid; gap: 1px; text-align: left; border: 0; background: none; color: var(--crm-text); padding: 7px 9px; border-radius: 8px; cursor: pointer; }
        .crm-doc-item:hover, .crm-doc-item:focus-visible { background: var(--crm-soft); outline: none; }
        .crm-doc-item b { font-size: 12.5px; }
        .crm-doc-item span { font-size: 11.5px; color: var(--crm-muted); }
        .crm-libcard { display: flex; gap: 10px; align-items: center; }
        .crm-media { display: grid; gap: 6px; margin-bottom: 4px; }
        .crm-media-img { display: block; max-width: min(18rem, 100%); max-height: 16rem; border-radius: 10px; object-fit: cover; background: var(--crm-soft); }
        .crm-media audio { width: min(18rem, 100%); height: 36px; }
        .crm-media-file { display: flex; gap: 10px; align-items: center; min-width: 0; padding: 8px 10px; border: 1px solid var(--crm-line); border-radius: 10px; background: var(--crm-panel); color: var(--crm-text); text-decoration: none; }
        .crm-media-file:hover { border-color: var(--crm-line-strong); }
        .crm-media-ext { flex: none; display: grid; place-items: center; width: 34px; height: 34px; border-radius: 8px; background: var(--crm-accent-soft); color: var(--crm-accent-2); font-size: 10px; font-weight: 700; text-transform: uppercase; }
        .crm-media-name { min-width: 0; display: grid; }
        .crm-media-name b { font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .crm-media-actions { display: flex; flex-wrap: wrap; gap: 10px; font-size: 12px; }
        .crm-media-actions a { color: var(--crm-accent-2); text-decoration: none; font-weight: 600; }
        .crm-media-actions a:hover { text-decoration: underline; }
        .crm-media-tag { font-size: 11px; color: var(--crm-muted); }
        .crm-libcard b { font-size: 13px; }
        .crm-outcome { display: grid; gap: 8px; }
        .crm-outcome-list { display: flex; flex-wrap: wrap; gap: 6px; }
        .crm-outcome-list button { border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: var(--crm-text); border-radius: 999px; padding: 5px 10px; font-size: 12px; font-weight: 600; cursor: pointer; }
        .crm-outcome-list button[aria-pressed=true] { background: var(--crm-action); border-color: var(--crm-action); color: var(--crm-action-text); }
        .crm-outcome input, .crm-outcome textarea { border: 1px solid var(--crm-line-strong); background: var(--crm-panel); color: inherit; border-radius: 8px; padding: 7px 8px; font: inherit; font-size: 13px; }
        .crm-outcome textarea { resize: vertical; min-height: 4.5rem; }
        .crm-lid-alert { display: flex; gap: 10px; align-items: flex-start; margin: 8px 14px 0; padding: 10px 12px; border-radius: 10px; font-size: 12.5px; line-height: 1.45; background: #fff4e5; color: #7a3e00; border: 1px solid #f5c27a; }
        .crm-lid-alert svg { flex: none; margin-top: 1px; }
        .dark .crm-lid-alert { background: rgb(66 40 8); color: #fcd9a4; border-color: rgb(146 84 14); }
        .crm-360 { margin: 0; display: grid; grid-template-columns: 4.5rem minmax(0, 1fr); gap: 6px 10px; font-size: 12px; }
        .crm-360 dt { color: var(--crm-muted); }
        .crm-360 dd { margin: 0; text-align: right; overflow-wrap: anywhere; }
        .crm-360 dd.is-ok { color: var(--crm-live); }
        .crm-360 dd.is-warn { color: var(--crm-warn); font-weight: 600; }
        .crm-360 dd.is-bad { color: var(--crm-fail); font-weight: 650; }
        .crm-ops-sum { display: flex; flex-wrap: wrap; gap: 6px; }
        .crm-ops-chip { display: inline-flex; align-items: center; gap: 5px; border-radius: 999px; padding: 2px 9px; font-size: 11.5px; font-weight: 650; }
        .crm-ops-chip.is-warn { background: var(--crm-warn-bg); color: var(--crm-warn); }
        .crm-ops-chip.is-info { background: var(--crm-accent-soft); color: var(--crm-accent); }
        .crm-ops-group { display: grid; gap: 5px; }
        .crm-ops-group > b { font-size: 11.5px; color: var(--crm-muted); font-weight: 650; }
        .crm-ops-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 5px; }
        .crm-ops-item { display: grid; gap: 2px; border: 1px solid var(--crm-line); border-left: 3px solid var(--crm-accent); border-radius: 9px; padding: 6px 9px; font-size: 12px; color: var(--crm-text); text-decoration: none; }
        .crm-ops-item.is-warn { border-left-color: var(--crm-warn); }
        a.crm-ops-item:hover { background: var(--crm-soft); }
        a.crm-ops-item:focus-visible { outline: 2px solid var(--crm-accent); outline-offset: 1px; }
        .crm-ops-top { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
        .crm-ops-top strong { font-weight: 650; overflow-wrap: anywhere; }
        .crm-ops-st { font-size: 10.5px; font-weight: 700; letter-spacing: .03em; color: var(--crm-accent); white-space: nowrap; }
        .crm-ops-item.is-warn .crm-ops-st { color: var(--crm-warn); }
        .crm-ops-meta { color: var(--crm-muted); font-size: 11.5px; overflow-wrap: anywhere; }
        .crm-ops-more { color: var(--crm-muted); font-size: 11.5px; }
        .crm-history { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
        .crm-history li { border: 1px solid var(--crm-line); border-radius: 10px; padding: 7px 9px; display: grid; gap: 3px; font-size: 12px; }
        .crm-history-top { display: flex; justify-content: space-between; gap: 8px; color: var(--crm-muted); }
        .crm-history-out { font-weight: 600; color: var(--crm-text); }
        .crm-history-thread { display: grid; gap: 4px; max-height: 14rem; overflow: auto; padding-top: 4px; border-top: 1px dashed var(--crm-line); margin-top: 3px; }
        .crm-history-thread p { margin: 0; font-size: 11.5px; line-height: 1.4; }
        .crm-history-thread p b { color: var(--crm-muted); font-weight: 600; }
        .crm-draft-btn { color: var(--crm-sol); }

        /* ============ Rediseño 2026-12 (igual a la maqueta): pantalla completa, columnas a ras, scroll propio ============ */
        .crm-inbox {
            --crm-ground: #f3f6fa;
            --crm-line: #dce4ee;
            --crm-text: #122033;
            --crm-muted: #55687e;
            --crm-faint: #6b7d92;
            --crm-ink-2: #3a4d63;
            --crm-chip: #eef3f8;
            --crm-accent: #052f60;
            --crm-accent-soft: #e3ecf8;
            --crm-select: #e9f0f9;
            --crm-select-ring: #c5d6ec;
            --crm-out: #dceafb;
            --crm-out-text: #0e2240;
            --crm-sol: #5b3cc4;
            --crm-sol-ink: #43289e;
            --crm-sol-bg: #f1edfc;
            --crm-sol-line: #ddd3f7;
            --crm-note-bg: #fff8eb;
            --crm-note-line: #ebd6a8;
            --crm-warn: #8a5200;
            --crm-live: #0b7046;
            --crm-live-bg: #e0f2e8;
            --crm-online: #12a05c;
            font-family: Inter, ui-sans-serif, system-ui, sans-serif;
        }
        .dark .crm-inbox {
            --crm-ground: rgb(9 15 29);
            --crm-ink-2: rgb(203 213 225);
            --crm-chip: rgb(30 41 59);
            --crm-select: rgb(22 40 66);
            --crm-select-ring: rgb(44 72 110);
            --crm-out-text: rgb(226 236 248);
            --crm-sol-ink: #c4b5fd;
            --crm-sol-line: rgb(76 62 130);
            --crm-online: #34d399;
        }

        @media (min-width: 1101px) {
            .crm-fullscreen .crm-board {
                gap: 0;
                grid-template-columns: 21.5rem minmax(0, 1fr) auto;
                grid-template-rows: minmax(0, 1fr);
                background: var(--crm-ground);
            }
            .crm-fullscreen .crm-pane { border-radius: 0; box-shadow: none; border-width: 0; height: 100%; }
            .crm-fullscreen .crm-board > .crm-pane:first-child { border-right: 1px solid var(--crm-line); }
            .crm-fullscreen .crm-talk { background: var(--crm-ground); }
            .crm-fullscreen .crm-side { width: 22rem; border-left: 1px solid var(--crm-line); }
            .crm-fullscreen .crm-side.is-collapsed { width: 0; border-left: 0; }
            .crm-fullscreen .crm-side.is-collapsed > * { display: none; }
        }

        /* Cola y panel del cliente: cada uno con su propio scroll, siempre dentro de la pantalla. */
        .crm-list { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; scrollbar-width: thin; padding: 4px 8px 12px; gap: 2px; }
        .crm-side-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; scrollbar-width: thin; padding: 16px; gap: 18px; }
        .crm-stream { overscroll-behavior: contain; scrollbar-width: thin; }

        /* ---------- Cola ---------- */
        .crm-queue-head { padding: 14px 14px 10px; gap: 10px; border-bottom: 0; }
        .crm-appbar { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
        .crm-back {
            display: inline-flex; align-items: center; gap: 6px; padding: 7px 10px;
            border: 1px solid var(--crm-line); border-radius: 10px; background: var(--crm-panel);
            color: var(--crm-accent); font-size: 12.5px; font-weight: 600; text-decoration: none; white-space: nowrap;
        }
        .crm-back:hover { background: #eef3f9; }
        .dark .crm-back:hover { background: var(--crm-soft); }
        .crm-back svg { width: 16px; height: 16px; }
        .crm-appbar-end { display: flex; align-items: center; gap: 4px; }
        .crm-appbar-end .crm-alerts { display: flex; align-items: center; }
        .crm-appbar-end .crm-bell { width: 38px; height: 38px; border: 0; border-radius: 10px; background: transparent; color: var(--crm-ink-2); display: grid; place-items: center; cursor: pointer; }
        .crm-appbar-end .crm-bell svg { width: 19px; height: 19px; }
        .crm-appbar-end .crm-bell:hover { background: #eef3f9; }
        .crm-appbar-end .crm-bell.is-on { color: var(--crm-live); }
        .crm-appbar-end .fi-topbar-database-notifications-btn { width: 38px; height: 38px; border-radius: 10px; color: var(--crm-ink-2); }
        .crm-appbar-end .fi-topbar-database-notifications-btn:hover { background: #eef3f9; }
        .crm-me-btn { display: inline-flex; align-items: center; border: 0 !important; background: transparent !important; padding: 4px 6px !important; border-radius: 10px; cursor: pointer; }
        .crm-me-btn:hover { background: #eef3f9 !important; }
        .crm-me { position: relative; width: 30px; height: 30px; border-radius: 50%; background: var(--crm-accent); color: #fff; font-weight: 700; font-size: 11.5px; display: grid; place-items: center; }
        .dark .crm-me { background: #0b4a86; }
        .crm-me i { position: absolute; right: -1px; bottom: -1px; width: 10px; height: 10px; border-radius: 50%; border: 2px solid var(--crm-panel); background: var(--crm-online); }
        .crm-me-btn.is-busy .crm-me i, .crm-me-btn.is-break .crm-me i { background: #e0a100; }
        .crm-me-btn.is-away .crm-me i, .crm-me-btn.is-offline .crm-me i { background: #8a9bb0; }
        .crm-app-title { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
        .crm-app-title h1 { margin: 0; font-size: 19px; font-weight: 700; letter-spacing: -0.01em; color: var(--crm-text); }
        .crm-app-panel { display: inline-flex; align-items: center; gap: 4px; font-size: 11.5px; color: var(--crm-muted); white-space: nowrap; }
        .crm-app-panel .crm-live { font-size: 11.5px; }
        .crm-search input { height: 38px; border-radius: 10px; background: #f6f9fc; border-color: var(--crm-line); padding-left: 12px; font-size: 13px; }
        .dark .crm-search input { background: var(--crm-raised); }
        .crm-sum { display: flex; flex-wrap: wrap; gap: 6px; }
        .crm-sum-btn {
            display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 11px; border-radius: 999px;
            border: 1px solid var(--crm-line); background: var(--crm-panel); color: var(--crm-ink-2); font-size: 12.5px; font-weight: 600; cursor: pointer;
        }
        .crm-sum-btn b { min-width: 18px; height: 18px; border-radius: 999px; display: grid; place-items: center; font-size: 11px; font-weight: 600; padding: 0 5px; background: var(--crm-chip); color: var(--crm-ink-2); letter-spacing: 0; }
        .crm-sum-btn small { display: none; }
        .crm-sum-btn:hover { background: #f2f6fb; }
        .crm-sum-btn[aria-pressed="true"] { background: var(--crm-accent); border-color: var(--crm-accent); color: #fff; }
        .crm-sum-btn[aria-pressed="true"] b { background: rgb(255 255 255 / 20%); color: #fff; }
        .dark .crm-sum-btn[aria-pressed="true"] { background: #0b4a86; border-color: #0b4a86; }
        .crm-sum-btn.is-hot:not([aria-pressed="true"]) b { background: #fcefd8; color: var(--crm-warn); }
        .crm-next { gap: 8px; }
        .crm-next .crm-btn { flex: 1 1 auto; height: 36px; border-radius: 10px; }
        .crm-lane-head { padding: 8px 8px 4px; background: var(--crm-panel); }
        .crm-lane-label { font-size: 10.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--crm-faint); }
        .crm-lane-dot { display: none; }
        .crm-row {
            grid-template-columns: 38px minmax(0, 1fr) auto; gap: 3px 10px; padding: 10px; border: 0; border-radius: 12px;
        }
        .crm-row:hover { background: #f2f6fb; }
        .dark .crm-row:hover { background: var(--crm-soft); }
        .crm-row.is-selected { background: var(--crm-select); box-shadow: inset 0 0 0 1px var(--crm-select-ring); border-color: transparent; }
        .crm-row .crm-av { width: 38px; height: 38px; font-size: 12.5px; font-weight: 700; background: var(--crm-accent-soft) !important; color: var(--crm-accent) !important; box-shadow: none !important; grid-row: span 3; }
        .crm-row .crm-av::before, .crm-row .crm-av::after { display: none; }
        .crm-row.is-selected .crm-av { background: var(--crm-accent) !important; color: #fff !important; }
        .dark .crm-row.is-selected .crm-av { background: #0b4a86 !important; }
        .crm-row-name { font-size: 13.5px; font-weight: 650; -webkit-line-clamp: 1; color: var(--crm-text); }
        .crm-row-time { font-size: 11.5px; font-weight: 400; color: var(--crm-muted) !important; }
        .crm-row-last { font-size: 12.5px; color: var(--crm-ink-2); }
        .crm-row-tags { gap: 5px; align-items: center; margin-top: 2px; }
        .crm-wait { font-size: 11px; font-weight: 700; border-radius: 6px; padding: 2px 7px; background: var(--crm-live-bg); color: var(--crm-live); font-variant-numeric: tabular-nums; }
        .crm-wait.is-warn { background: #fcefd8; color: var(--crm-warn); }
        .crm-wait.is-late { background: #fde7e4; color: #b42318; }
        .dark .crm-wait.is-warn { background: var(--crm-warn-bg); color: #fcd34d; }
        .dark .crm-wait.is-late { background: var(--crm-fail-bg); color: #fda4af; }
        .crm-tag { font-size: 11px; font-weight: 600; border-radius: 6px; padding: 2px 7px; }
        .crm-tag.is-area { background: var(--crm-chip); color: var(--crm-ink-2); padding: 2px 7px; }
        .crm-tag.is-mine-soft, .crm-tag.is-for { background: var(--crm-accent-soft); color: var(--crm-accent); font-weight: 650; }
        .dark .crm-tag.is-mine-soft, .dark .crm-tag.is-for { color: rgb(140 200 245); }
        .crm-new { margin-left: auto; min-width: 19px; height: 19px; border-radius: 999px; background: var(--crm-online); color: #fff; font-size: 10.5px; font-weight: 700; display: inline-grid; place-items: center; padding: 0 7px; }
        .crm-row-sla { display: none; }
        .crm-list-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 14px; font-size: 12px; color: var(--crm-muted); border-top: 1px solid var(--crm-line); }
        .crm-foot-status { display: inline-flex; align-items: center; gap: 6px; }
        .crm-foot-status i { width: 8px; height: 8px; border-radius: 50%; background: var(--crm-online); }
        .crm-foot-status.is-down { color: #b42318; font-weight: 600; }
        .crm-foot-status.is-down i { background: #b42318; }
        .crm-foot-keys { display: inline-flex; align-items: center; gap: 3px; cursor: help; }

        /* ---------- Encabezado de la conversación ---------- */
        .crm-case-head { display: flex; align-items: center; gap: 12px; padding: 12px 20px; background: var(--crm-panel); border-bottom: 1px solid var(--crm-line); flex-wrap: wrap; }
        .crm-case-head .crm-ring { width: 40px; height: 40px; flex: none; background: var(--crm-accent-soft) !important; color: var(--crm-accent); font-weight: 700; box-shadow: none !important; }
        .crm-case-head .crm-ring > span { background: transparent !important; color: var(--crm-accent); font-size: 14px; }
        .crm-case-who { min-width: 0; flex: 1 1 160px; display: flex; flex-direction: column; gap: 2px; }
        .crm-case-line { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .crm-case-name { margin: 0; font-size: 15.5px; font-weight: 700; line-height: 1.3; }
        .crm-case-line .crm-chip-state { font-size: 11px; font-weight: 700; border-radius: 999px; padding: 2px 9px; border: 0; }
        .crm-case-line .crm-chip-state i { display: none; }
        .crm-case-line .crm-chip-state.is-mine { background: var(--crm-live-bg); color: var(--crm-live); }
        .crm-case-chips { display: flex; align-items: center; gap: 4px 6px; flex-wrap: wrap; font-size: 12px; color: var(--crm-muted); }
        .crm-case-phone { font-size: 12px; color: var(--crm-muted); }
        .crm-case-dot { color: var(--crm-faint); }
        .crm-case-meta { color: var(--crm-muted); }
        .crm-case-actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .crm-hbtn {
            display: inline-flex; align-items: center; gap: 6px; height: 36px; padding: 0 12px;
            border: 1px solid var(--crm-line); background: var(--crm-panel); border-radius: 10px;
            font-size: 12.5px; font-weight: 600; color: var(--crm-text); cursor: pointer; white-space: nowrap;
        }
        .crm-hbtn svg { width: 15px; height: 15px; }
        .crm-hbtn:hover { background: #eef3f9; }
        .dark .crm-hbtn:hover { background: var(--crm-soft); }
        .crm-hbtn.is-primary { background: var(--crm-accent); border-color: var(--crm-accent); color: #fff; padding: 0 14px; }
        .crm-hbtn.is-primary:hover { filter: brightness(1.08); background: var(--crm-accent); }
        .dark .crm-hbtn.is-primary { background: #0b4a86; border-color: #0b4a86; }
        .crm-hbtn.is-icon { width: 36px; padding: 0; justify-content: center; color: var(--crm-ink-2); }
        .crm-hbtn.is-icon svg { width: 17px; height: 17px; }
        .crm-hbtn[disabled] { opacity: .6; cursor: progress; }
        .crm-case-head .crm-icon-btn { width: 36px; height: 36px; border-radius: 10px; border: 1px solid var(--crm-line); }

        .crm-solia-card { margin: 12px 20px 0; display: flex; gap: 12px; align-items: flex-start; background: var(--crm-sol-bg); border: 1px solid var(--crm-sol-line); border-radius: 14px; padding: 12px 14px; flex: 0 0 auto; }
        .crm-solia-ico { width: 28px; height: 28px; border-radius: 8px; background: var(--crm-sol); color: #fff; display: grid; place-items: center; flex: none; }
        .crm-solia-ico svg { width: 16px; height: 16px; }
        .crm-solia-text { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
        .crm-solia-text b { font-size: 12.5px; color: var(--crm-sol-ink); }
        .crm-solia-text span { font-size: 13px; line-height: 1.45; color: var(--crm-text); }

        /* ---------- Conversación ---------- */
        .crm-stream { background: var(--crm-ground); padding: 14px 20px; gap: 6px; }
        .crm-event { align-self: center; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--crm-ink-2); border: 1px dashed #c8d4e2; background: var(--crm-panel); border-radius: 999px; padding: 4px 12px; margin: 8px 0; }
        .dark .crm-event { border-color: var(--crm-line-strong); }
        .crm-event::before, .crm-event::after { display: none; }
        .crm-bubble { max-width: 68%; border-radius: 16px; padding: 9px 12px 6px; box-shadow: 0 1px 1px rgb(18 32 51 / 6%); }
        .crm-bubble p { font-size: 14px; line-height: 1.45; }
        .crm-bubble.is-in { background: var(--crm-panel); }
        .crm-bubble.is-in.is-first { border-top-left-radius: 4px; border-bottom-left-radius: 16px; }
        .crm-bubble.is-out { background: var(--crm-out); box-shadow: none; border-bottom-right-radius: 16px; }
        .crm-bubble.is-out p { color: var(--crm-out-text); }
        .crm-bubble.is-out.is-first { border-top-right-radius: 4px; }
        .crm-bubble.is-bot { background: var(--crm-sol-bg); }
        .crm-bubble.is-bot p { color: var(--crm-text); }
        .crm-by { font-size: 11.5px; font-weight: 650; color: var(--crm-accent); }
        .crm-by.is-bot { color: var(--crm-sol-ink); }
        .crm-bubble.is-note { border-radius: 12px; border: 1px solid var(--crm-note-line); background: var(--crm-note-bg); box-shadow: none; }
        .crm-bubble.is-note .crm-by { color: var(--crm-warn); font-weight: 700; }
        .crm-meta { font-size: 11px; color: var(--crm-faint); }
        .crm-ticks.is-read { color: #1d78d6; }

        /* ---------- Barra para escribir ---------- */
        .crm-compose { border: 1px solid var(--crm-line); border-radius: 16px; background: var(--crm-panel); box-shadow: 0 2px 8px rgb(18 32 51 / 5%); padding: 8px 10px 10px; gap: 4px; }
        .crm-compose:focus-within { border-color: var(--crm-line); box-shadow: 0 2px 8px rgb(18 32 51 / 5%), 0 0 0 3px color-mix(in srgb, var(--crm-accent) 12%, transparent); }
        .crm-compose-tabs { display: flex; align-items: center; gap: 4px; }
        .crm-ctab { height: 30px; padding: 0 12px; border-radius: 8px; border: 0; background: transparent; color: var(--crm-muted); font-size: 12.5px; font-weight: 600; cursor: pointer; }
        .crm-ctab[aria-selected="true"] { background: var(--crm-accent-soft); color: var(--crm-accent); }
        .crm-ctab.is-note[aria-selected="true"] { background: #fcefd8; color: var(--crm-warn); }
        .dark .crm-ctab[aria-selected="true"] { color: rgb(140 200 245); }
        .dark .crm-ctab.is-note[aria-selected="true"] { background: var(--crm-warn-bg); color: #fcd34d; }
        .crm-ctab-hint { margin-left: auto; font-size: 11.5px; color: var(--crm-muted); display: inline-flex; align-items: center; gap: 4px; }
        .crm-qchips { display: flex; gap: 6px; flex-wrap: wrap; padding: 4px 2px 0; }
        .crm-qchip { font-size: 12px; font-weight: 500; color: var(--crm-ink-2); border: 1px solid var(--crm-line); background: #f6f9fc; border-radius: 999px; padding: 4px 10px; cursor: pointer; max-width: 14rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crm-qchip:hover { background: #eef3f9; }
        .dark .crm-qchip { background: var(--crm-raised); }
        .crm-compose textarea { font-size: 14px; line-height: 1.5; padding: 8px 4px 4px; border-radius: 8px; background: transparent; }
        .crm-compose.is-note textarea { background: var(--crm-note-bg); padding-left: 8px; }
        .crm-compose-bar { display: flex; align-items: center; gap: 4px; }
        .crm-tool.is-icon { width: 36px; height: 36px; padding: 0; justify-content: center; border: 0; background: transparent; border-radius: 10px; color: var(--crm-ink-2); }
        .crm-tool.is-icon svg { width: 18px; height: 18px; }
        .crm-tool.is-icon:hover { background: #eef3f9; }
        .crm-compose-hint { margin-left: 6px; font-size: 11.5px; color: var(--crm-muted); white-space: nowrap; }
        .crm-send {
            margin-left: auto; width: auto !important; height: 38px !important; padding: 0 16px; border: 0; border-radius: 10px !important;
            display: inline-flex; align-items: center; gap: 7px; font-size: 13px; font-weight: 600; color: #fff; background: var(--crm-accent); cursor: pointer;
        }
        .crm-send svg { width: 15px; height: 15px; }
        .crm-send[disabled] { opacity: .55; cursor: not-allowed; }
        .crm-compose.is-note .crm-send { background: var(--crm-warn); }
        .dark .crm-send { background: #0b4a86; }

        /* ---------- Panel del cliente ---------- */
        .crm-fullscreen .crm-side .crm-side-head.crm-id { display: none; }
        .crm-h { font-size: 10.5px; font-weight: 700; letter-spacing: .08em; color: var(--crm-faint); }
        .crm-h .crm-sol-k { color: var(--crm-sol-ink); background: none; padding: 0; letter-spacing: .08em; }
        .crm-ficha.is-match { border: 1px solid #cfe3d7; background: #f2faf5; border-radius: 12px; padding: 10px 12px; color: var(--crm-ink-2); }
        .dark .crm-ficha.is-match { border-color: rgb(30 80 55); background: rgb(12 36 24); }
        .crm-ficha.is-match .crm-ficha-ico { width: 24px; height: 24px; border-radius: 50%; background: var(--crm-live); color: #fff; display: grid; place-items: center; font-size: 12px; flex: none; }
        .crm-ficha.is-match b { font-size: 13px; color: var(--crm-text); }
        .crm-360 { grid-template-columns: 6.5rem minmax(0, 1fr); gap: 7px 10px; font-size: 12.5px; }
        .crm-360 dt { color: var(--crm-muted); }
        .crm-360 dd.is-ok { font-weight: 600; color: var(--crm-live); }
        .crm-ops-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
        .crm-ops-sum { display: inline-flex; gap: 5px; }
        .crm-ops-chip { font-size: 11px; font-weight: 700; padding: 2px 8px; }
        .crm-ops-chip.is-info { background: var(--crm-accent-soft); color: var(--crm-accent); }
        .crm-ops-group > b { display: none; }
        .crm-ops-item { border: 1px solid var(--crm-line); border-left: 1px solid var(--crm-line); border-radius: 10px; padding: 8px 10px; }
        .crm-ops-item.is-warn { border-left-color: var(--crm-line); }
        a.crm-ops-item:hover { background: #f2f6fb; }
        .crm-ops-top strong { font-size: 12.5px; }
        .crm-ops-st { color: var(--crm-accent); }
        .crm-ops-item.is-warn .crm-ops-st { color: var(--crm-warn); }
    </style>

    @php
        $viewer = $viewerId;
        $rows = $board['rows'];
        $mine = $case !== null && $case['taken'] && $viewer !== null && $case['taken_by'] === $viewer;
        $context = $case['context'] ?? [];
        $currency = (string) config('crm-inbox.quote_currency', 'USD');
        $quickReplies = $case !== null && $case['taken'] ? $this::quickReplies($case) : [];
        $documents = $mine ? $this->documentsFor($case) : [];
        $copilot = $case !== null ? $this->copilot($case) : null;
        $suggestion = $mine ? ($copilot['suggestion'] ?? null) : null;
        $lanes = \App\Support\CrmInbox\CrmInboxQueue::lanes($rows, $viewer, true);
        $laneCount = collect($lanes)->mapWithKeys(fn (array $lane): array => [$lane['key'] => count($lane['rows'])]);
        $givenName = $case !== null && $case['name'] !== 'Sin nombre' ? \App\Support\CrmInbox\CrmAnalystName::given($case['name']) : '';
        $hhmm = fn (?int $timestamp): string => $timestamp ? \Illuminate\Support\Carbon::createFromTimestamp($timestamp)->timezone('America/Caracas')->format('H:i') : '';
    @endphp

    <div
        class="crm-inbox"
        data-case="{{ $case['handoff_id'] ?? '' }}"
        {{-- Los valores del servidor viajan en data-*: si cambiaran dentro de x-data, cada repintado crearía un estado Alpine nuevo y lo ya montado (el modal) quedaría con el viejo. --}}
        data-server-now="{{ $serverNow }}"
        data-sla-warn="{{ $slaWarnSeconds }}"
        data-sla-late="{{ $slaLateSeconds }}"
        data-viewer="{{ $viewer ?? '' }}"
        x-data="{
            q: '',
            filter: 'all',
            tag: '',
            sideOpen: true,
            now: Date.now(),
            skew: 0,
            warn: 0,
            late: 0,
            me: null,
            taking: false,
            finishing: false,
            confirm: { open: false, title: '', body: '', label: '', danger: true, run: null, outcome: false, picked: '', note: '', reason: false, reasonText: '' },
            filing: { loading: false, failed: false, files: [], suggestions: [], results: [], term: '', searching: false, choice: '', choiceLabel: '', seq: 0 },
            timer: null,
            ticks: 0,
            alerted: {},
            seen: {},
            init() {
                const server = this.$el.dataset;
                this.skew = Number(server.serverNow) * 1000 - Date.now();
                this.warn = Number(server.slaWarn);
                this.late = Number(server.slaLate);
                this.me = server.viewer === '' ? null : Number(server.viewer);
                try {
                    this.filter = localStorage.getItem('crm-inbox-filter') || 'all';
                    this.sideOpen = localStorage.getItem('crm-inbox-side') !== 'closed';
                    this.seen = JSON.parse(localStorage.getItem('crm-inbox-seen') || '{}') || {};
                } catch (error) {}
                if (!['all', 'reply', 'open', 'waiting'].includes(this.filter)) this.filter = 'all';
                this.markSeen();
                this.$nextTick(() => this.watchLate(true));
                this.timer = setInterval(() => {
                    this.now = Date.now();
                    if (++this.ticks % 10 === 0) this.watchLate(false);
                }, 1000);
            },
            lateRows(lane) {
                return [...this.$root.querySelectorAll('.crm-lane[data-lane=' + lane + '] .crm-row')].filter((row) => {
                    const waited = this.waited(Number(row.dataset.since) || null);
                    return waited !== null && waited >= this.late;
                });
            },
            watchLate(quiet) {
                ['reply', 'open'].forEach((lane) => {
                    this.lateRows(lane).forEach((row) => {
                        const key = row.dataset.handoff + ':' + row.dataset.since;
                        if (this.alerted[key]) return;
                        this.alerted[key] = true;
                        if (quiet) return;
                        window.dispatchEvent(new CustomEvent('crm-late', { detail: { id: row.dataset.handoff, since: row.dataset.since, name: row.dataset.name || 'Un cliente', lane } }));
                    });
                });
            },
            async jump(anchor) {
                if (!anchor) return;
                let el = document.getElementById(anchor);
                if (!el && anchor.startsWith('crm-bot-')) {
                    await this.$wire.openSummary();
                    await new Promise((resolve) => setTimeout(resolve, 80));
                    el = document.getElementById(anchor);
                }
                if (!el) return;
                const still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                el.scrollIntoView({ block: 'center', behavior: still ? 'auto' : 'smooth' });
                el.classList.remove('is-flash');
                void el.offsetWidth;
                el.classList.add('is-flash');
            },
            destroy() {
                clearInterval(this.timer);
            },
            waited(since) {
                if (!since) return null;
                return Math.max(0, Math.floor((this.now + this.skew) / 1000) - since);
            },
            clock(since) {
                const s = this.waited(since);
                if (s === null) return '';
                if (s < 3600) return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
                if (s < 86400) return Math.floor(s / 3600) + ' h ' + String(Math.floor((s % 3600) / 60)).padStart(2, '0') + ' min';
                return Math.floor(s / 86400) + ' d ' + Math.floor((s % 86400) / 3600) + ' h';
            },
            level(since, held) {
                if (held) return 'is-held';
                const s = this.waited(since);
                if (s === null || s < this.warn) return 'is-ok';
                return s < this.late ? 'is-warn' : 'is-late';
            },
            ring(since, held) {
                const s = this.waited(since);
                return '--crm-p:' + (held ? 100 : (s === null ? 0 : Math.min(100, (s / this.late) * 100)));
            },
            visible(el) {
                const needle = this.q.trim().toLocaleLowerCase();
                const text = (el.dataset.find || '').toLocaleLowerCase();
                if (needle !== '' && !text.includes(needle)) return false;
                if (this.filter !== 'all' && el.closest('[data-lane]')?.dataset.lane !== this.filter) return false;
                if (this.tag !== '' && !(el.dataset.tags || '').includes(',' + this.tag + ',')) return false;
                return true;
            },
            setTag(value) {
                this.tag = this.tag === String(value) ? '' : String(value);
            },
            setFilter(value) {
                this.filter = this.filter === value ? 'all' : value;
                try { localStorage.setItem('crm-inbox-filter', this.filter) } catch (error) {}
            },
            markSeen() {
                const id = this.$root.dataset.case || '';
                if (id === '') return;
                this.seen[id] = Math.floor((Date.now() + this.skew) / 1000);
                const keys = Object.keys(this.seen);
                if (keys.length > 300) keys.sort((a, b) => this.seen[a] - this.seen[b]).slice(0, keys.length - 300).forEach((key) => delete this.seen[key]);
                try { localStorage.setItem('crm-inbox-seen', JSON.stringify(this.seen)) } catch (error) {}
            },
            unread(el) {
                if (el.classList.contains('is-selected')) return false;
                const lane = el.closest('[data-lane]')?.dataset.lane;
                if (lane !== 'reply' && lane !== 'open') return false;
                const since = Number(el.dataset.since) || 0;
                return since > 0 && since > (this.seen[el.dataset.handoff] || 0);
            },
            draftOf(id) {
                try { return (sessionStorage.getItem('crm-draft-' + id) || '').trim() } catch (error) { return '' }
            },
            ago(since) {
                const s = this.waited(since);
                if (s === null) return '';
                if (s < 60) return 'menos de 1 min';
                if (s < 3600) return Math.floor(s / 60) + ' min';
                if (s < 86400) return Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min';
                return Math.floor(s / 86400) + ' d';
            },
            toggleSide() {
                this.sideOpen = !this.sideOpen;
                try { localStorage.setItem('crm-inbox-side', this.sideOpen ? 'open' : 'closed') } catch (error) {}
            },
            ask(options) {
                this.confirm = { open: true, danger: true, action: '', outcome: false, picked: '', note: '', reason: false, reasonText: '', ...options };
                this.filing = { loading: false, failed: false, files: [], suggestions: [], results: [], term: '', searching: false, choice: '', choiceLabel: '', seq: this.filing.seq + 1 };
                if (['finish', 'release', 'close'].includes(this.confirm.action)) this.loadFiling();
            },
            async loadFiling() {
                const seq = this.filing.seq;
                this.filing.loading = true;
                try {
                    const context = await this.$wire.filingContext();
                    if (seq !== this.filing.seq) return;
                    this.filing.files = Array.isArray(context?.files) ? context.files : [];
                    this.filing.suggestions = Array.isArray(context?.suggestions) ? context.suggestions : [];
                } catch (error) {
                    if (seq === this.filing.seq) this.filing.failed = true;
                } finally {
                    if (seq === this.filing.seq) this.filing.loading = false;
                }
            },
            async searchCases() {
                const term = this.filing.term.trim();
                const seq = this.filing.seq;
                if (term.length < 3) { this.filing.results = []; return; }
                this.filing.searching = true;
                try {
                    const results = await this.$wire.searchTelemedicineCases(term);
                    if (seq === this.filing.seq && term === this.filing.term.trim()) this.filing.results = Array.isArray(results) ? results : [];
                } catch (error) {
                    if (seq === this.filing.seq) this.filing.results = [];
                } finally {
                    if (seq === this.filing.seq) this.filing.searching = false;
                }
            },
            pickCase(option) {
                this.filing.choice = option ? String(option.id) : 'none';
                this.filing.choiceLabel = option ? option.label + (option.detail ? ' · ' + option.detail : '') : 'No corresponden a ningún caso';
            },
            canAccept() {
                if (this.confirm.reason) { const length = (this.confirm.reasonText || '').trim().length; return length >= {{ $forceReasonMin }} && length <= {{ $forceReasonMax }}; }
                if (this.filing.loading || this.filing.failed) return false;
                if (this.filing.files.length > 0 && this.filing.choice === '') return false;
                if (!this.confirm.outcome) return true;
                if (this.confirm.picked === '') return false;
                return this.confirm.picked !== 'otro' || this.confirm.note.trim() !== '';
            },
            accept() {
                if (!this.canAccept()) return;
                const action = this.confirm.action;
                const run = this.confirm.run;
                const picked = this.confirm.picked;
                const note = this.confirm.note.trim();
                const filing = this.filing.files.length > 0 ? this.filing.choice : '';
                this.confirm.open = false;
                if (action === 'finish') this.$wire.finish(picked, note, filing);
                else if (action === 'release') this.$wire.release(picked, note, filing);
                else if (action === 'close') this.$wire.close(picked, note, filing);
                else if (action === 'force_close') this.$wire.forceClose((this.confirm.reasonText || '').trim());
                else if (typeof run === 'function') run();
            },
            /**
             * Finalizar en un clic. Solo si el cliente envió archivos se abre el diálogo, para elegir a qué
             * caso de telemedicina van. Si no se puede revisar, el servidor vuelve a validar los archivos.
             */
            async finishNow() {
                if (this.finishing || this.confirm.open) return;
                this.finishing = true;
                try {
                    let files = [];
                    try {
                        const context = await this.$wire.filingContext();
                        files = Array.isArray(context?.files) ? context.files : [];
                    } catch (error) {
                        files = [];
                    }
                    if (files.length > 0) {
                        this.ask({
                            title: 'El cliente envió archivos',
                            body: 'Indica a qué caso de telemedicina van y se finaliza la conversación. El cliente recibirá el mensaje de cierre.',
                            label: 'Finalizar conversación',
                            action: 'finish',
                            danger: false,
                        });
                        return;
                    }
                    await this.$wire.finish('', '', '');
                } finally {
                    this.finishing = false;
                }
            },
            async take() {
                if (this.taking || !this.$root.querySelector('[data-take]')) return;
                this.taking = true;
                try { await this.$wire.take() } finally { this.taking = false }
            },
            step(direction) {
                const rows = [...this.$root.querySelectorAll('.crm-row')].filter((row) => row.offsetParent !== null);
                if (rows.length === 0) return;
                const current = rows.findIndex((row) => row.classList.contains('is-selected'));
                const next = rows[Math.min(rows.length - 1, Math.max(0, current === -1 ? 0 : current + direction))];
                if (next && !next.classList.contains('is-selected')) {
                    next.click();
                    next.scrollIntoView({ block: 'nearest' });
                }
            },
            keys(event) {
                if (this.confirm.open || event.defaultPrevented || event.metaKey || event.ctrlKey || event.altKey) return;
                const target = event.target;
                if (target && (target.closest('input, textarea, select, [contenteditable]') || target.closest('.fi-modal'))) return;
                const key = event.key.toLowerCase();
                if (key === 'j' || key === 'k') { event.preventDefault(); this.step(key === 'j' ? 1 : -1); }
                else if (key === 't') { event.preventDefault(); this.take(); }
                else if (key === 'q') { const quote = this.$root.querySelector('[data-quote]'); if (quote) { event.preventDefault(); quote.click(); } }
                else if (key === 'r') { const draft = this.$root.querySelector('.crm-compose textarea'); if (draft) { event.preventDefault(); draft.focus(); } }
                else if (key === '/') { event.preventDefault(); this.$refs.search && this.$refs.search.focus(); }
                else if (key === 'n') { const next = this.$root.querySelector('[data-next]'); if (next && !next.disabled) { event.preventDefault(); next.click(); } }
                else if (key === 'd') { event.preventDefault(); window.dispatchEvent(new CustomEvent('crm-docs')); }
                else if (key === 'a') { event.preventDefault(); window.dispatchEvent(new CustomEvent('crm-attach')); }
                else if (key === 'e') { event.preventDefault(); window.dispatchEvent(new CustomEvent('crm-emoji')); }
                else if (key === 'b') { event.preventDefault(); window.dispatchEvent(new CustomEvent('crm-draft')); }
                else if (key === 'f') { const finish = this.$root.querySelector('[data-finish]'); if (finish && !finish.disabled) { event.preventDefault(); finish.click(); } }
            },
            follow(force) {
                const el = this.$refs.stream;
                if (!el) return;
                const gap = el.scrollHeight - el.scrollTop - el.clientHeight;
                if (force || gap < 160) el.scrollTop = el.scrollHeight;
            }
        }"
        x-on:keydown.window="keys($event)"
        x-on:crm-ask="ask($event.detail)"
        x-on:crm-finish="finishNow()"
        x-init="
            $nextTick(() => follow(true));
            if (window.Livewire && !window.__crmInboxHook) {
                window.__crmInboxHook = true;
                Livewire.hook('morphed', () => {
                    const root = document.querySelector('.crm-inbox');
                    if (root && window.Alpine) Alpine.$data(root)?.markSeen?.();
                    const el = root?.querySelector('.crm-stream');
                    if (!root || !el) return;
                    const id = root.dataset.case || '';
                    const changed = id !== (root.dataset.seen || '');
                    root.dataset.seen = id;
                    const gap = el.scrollHeight - el.scrollTop - el.clientHeight;
                    if (changed || gap < 160) el.scrollTop = el.scrollHeight;
                });
            }
        "
    >
        {{-- Sondeo por huella: si la cola y el hilo no cambiaron, el servidor solo lee un contador en Redis y no repinta.
             2 s con un caso en atención (el analista conversa en tiempo real); 4 s en la bandeja. --}}
        @if ($case !== null && $case['taken'])
            <span wire:key="crm-poll-fast" wire:poll.2s="heartbeat" hidden></span>
        @else
            <span wire:key="crm-poll-slow" wire:poll.4s="heartbeat" hidden></span>
        @endif

        <div class="crm-board {{ $case ? 'has-case' : '' }}">
            <section class="crm-pane" aria-label="Cola">
                <div class="crm-queue-head">
                    <div class="crm-appbar">
                        <a class="crm-back" href="{{ filament()->getCurrentPanel()?->getUrl() ?? url('/') }}" title="Volver al panel de IntegraCorp">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                            Volver a IntegraCorp
                        </a>
                        <div class="crm-appbar-end">
                        <div
                                class="crm-alerts"
                                wire:ignore
                                x-data="{
                                    state: 'off',
                                    key: @js((string) config('crm-inbox.push_public_key')),
                                    async init() {
                                        if (this.key === '' || !('Notification' in window) || !('serviceWorker' in navigator) || !('PushManager' in window)) {
                                            this.state = 'unavailable';
                                            return;
                                        }
                                        if (Notification.permission === 'denied') {
                                            this.state = 'blocked';
                                            return;
                                        }
                                        if (Notification.permission === 'granted') {
                                            await this.remember();
                                        }
                                    },
                                    async worker() {
                                        return navigator.serviceWorker.register('/crm-inbox/sw.js?v=5', { scope: '/crm-inbox/' });
                                    },
                                    async remember() {
                                        const reg = await this.worker();
                                        const existing = await reg.pushManager.getSubscription();
                                        if (!existing) {
                                            this.state = 'off';
                                            return;
                                        }
                                        await this.$wire.savePushSubscription(existing.toJSON(), true);
                                        this.state = 'on';
                                    },
                                    keyBytes(value) {
                                        const padding = '='.repeat((4 - (value.length % 4)) % 4);
                                        const base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');
                                        const raw = atob(base64);
                                        const bytes = new Uint8Array(raw.length);
                                        for (let index = 0; index < raw.length; index++) bytes[index] = raw.charCodeAt(index);
                                        return bytes;
                                    },
                                    async enable() {
                                        try {
                                            const permission = await Notification.requestPermission();
                                            if (permission !== 'granted') {
                                                this.state = permission === 'denied' ? 'blocked' : 'off';
                                                return;
                                            }
                                            const reg = await this.worker();
                                            const sub = await reg.pushManager.subscribe({
                                                userVisibleOnly: true,
                                                applicationServerKey: this.keyBytes(this.key),
                                            });
                                            await this.$wire.savePushSubscription(sub.toJSON());
                                            this.state = 'on';
                                        } catch {
                                            this.state = 'off';
                                        }
                                    }
                                }"
                            >
                                <button type="button" class="crm-bell" x-show="state === 'off'" x-on:click="enable()" title="Activar avisos en este navegador" aria-label="Activar avisos">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M4 11V7a4 4 0 018 0v4l1 1.5H3z"/><path d="M6.5 14a1.5 1.5 0 003 0"/><path d="M2 2l12 12"/></svg>
                                </button>
                                <span class="crm-bell is-on" x-cloak x-show="state === 'on'" title="Avisos activos: este navegador te avisa cuando entra un caso" role="img" aria-label="Avisos activos">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M4 11V7a4 4 0 018 0v4l1 1.5H3z"/><path d="M6.5 14a1.5 1.5 0 003 0"/></svg>
                                </span>
                                <span class="crm-bell is-blocked" x-cloak x-show="state === 'blocked'" title="Avisos bloqueados en este navegador. Actívalos en la configuración del sitio." role="img" aria-label="Avisos bloqueados">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M4 11V7a4 4 0 018 0v4l1 1.5H3z"/><path d="M6.5 14a1.5 1.5 0 003 0"/><path d="M2 2l12 12"/></svg>
                                </span>
                            </div>
                            @if (filament()->auth()->check() && filament()->hasDatabaseNotifications())
                                @livewire(filament()->getDatabaseNotificationsLivewireComponent(), [
                                    'lazy' => filament()->hasLazyLoadedDatabaseNotifications(),
                                    'position' => \Filament\Enums\DatabaseNotificationsPosition::Topbar,
                                ], key('crm-inbox-database-notifications'))
                            @endif
                            <div
                                class="crm-presence crm-menu-wrap"
                                x-data="{
                                    open: false,
                                    pos: '',
                                    place() {
                                        const rect = this.$refs.trigger.getBoundingClientRect();
                                        const width = Math.min(288, window.innerWidth - 16);
                                        const left = Math.min(Math.max(8, rect.left), window.innerWidth - width - 8);
                                        this.pos = `position: fixed; top: ${Math.round(rect.bottom + 6)}px; left: ${Math.round(left)}px; right: auto; width: ${width}px; min-width: 0; max-width: ${width}px; z-index: 50;`;
                                    },
                                    toggle() {
                                        if (! this.open) {
                                            this.place();
                                        }

                                        this.open = ! this.open;
                                    },
                                }"
                                x-on:keydown.escape.stop="open = false"
                                x-on:click.outside="open = false"
                                x-on:resize.window="open = false"
                                x-on:scroll.window="open = false"
                            >
                                <button type="button" x-ref="trigger" class="crm-presence-btn crm-me-btn is-{{ $presence }}" x-on:click="toggle()" x-bind:aria-expanded="open" aria-haspopup="true" title="{{ $presenceOptions[$presence]['hint'] ?? '' }}">
                                    <span class="crm-me" aria-hidden="true">{{ $mark((string) (auth()->user()?->name ?? '')) }}<i></i></span>
                                    <span class="crm-sr">Tu estado: {{ $presenceOptions[$presence]['label'] ?? 'Disponible' }}</span>
                                </button>
                                <div class="crm-menu" x-cloak x-show="open" x-transition.origin.top.left role="menu" aria-label="Tu estado" x-bind:style="pos">
                                    @foreach ($presenceOptions as $value => $option)
                                        <button type="button" role="menuitemradio" aria-checked="{{ $presence === $value ? 'true' : 'false' }}" x-on:click="open = false; $wire.setPresence(@js($value))" wire:key="presence-{{ $value }}">
                                            <span class="crm-presence-btn is-{{ $value }}" style="border: 0; padding: 0; background: none;" aria-hidden="true"><i></i></span>
                                            <span class="crm-menu-text"><span>{{ $option['label'] }}</span><small>{{ $option['hint'] }}</small></span>
                                        </button>
                                    @endforeach
                                    @if (is_array($myDay ?? null))
                                        <div class="crm-myday" role="group" aria-label="Tu gestión de hoy">
                                            <strong>Tu gestión de hoy</strong>
                                            @if ($myDay === [])
                                                <small>Todavía no hay movimientos hoy.</small>
                                            @else
                                                <dl>
                                                    <dt>Atendidos</dt><dd>{{ $myDay['attended'] }}</dd>
                                                    <dt>Derivados</dt><dd>{{ $myDay['derived'] }}</dd>
                                                    <dt>Finalizados</dt><dd>{{ $myDay['finished'] }}</dd>
                                                    <dt>Al bot</dt><dd>{{ $myDay['released'] }}</dd>
                                                    <dt>Mensajes</dt><dd>{{ $myDay['messages'] }}</dd>
                                                    <dt>1.ª respuesta</dt><dd>{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($myDay['first_reply_median']) }}</dd>
                                                    <dt>Conectado</dt><dd>{{ \App\Filament\Business\Pages\GestionAnalistasWhatsapp::hours((int) $myDay['connected_seconds']) }}</dd>
                                                    <dt>Avisos sin tomar</dt><dd>{{ $myDay['alerts_missed'] }}</dd>
                                                </dl>
                                                <small>Se actualiza cada minuto. Solo tú ves estos números aquí.</small>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="crm-app-title">
                        <h1>Atención WhatsApp</h1>
                        <span class="crm-app-panel">
                            <span class="crm-live" title="La cola se actualiza sola"><i aria-hidden="true"></i>En vivo</span>
                            · {{ ['business' => 'Negocios', 'operations' => 'Operaciones', 'administration' => 'Administración'][filament()->getCurrentPanel()?->getId()] ?? 'IntegraCorp' }}
                        </span>
                        @if ($board['count'] === 0)
                            <span class="crm-sr">Nadie está esperando.</span>
                        @endif
                    </div>

                    <div
                        wire:ignore
                        x-data="{
                            incomingTitle: '',
                            incomingBody: '',
                            incomingId: '',
                            known: [],
                            seen: [],
                            init() {
                                this.known = this.ids();
                                if ('serviceWorker' in navigator) {
                                    navigator.serviceWorker.addEventListener('message', (event) => {
                                        const data = event.data || {};
                                        if (data.type === 'crm-handoff') this.ring(data.tag, data.title, data.body);
                                        if (data.type === 'crm-open' && data.handoffId) this.$wire.select(String(data.handoffId));
                                    });
                                }
                                if (window.Livewire) {
                                    Livewire.hook('morphed', () => this.watchQueue());
                                }
                            },
                            ids() {
                                return [...document.querySelectorAll('.crm-list [data-handoff]')].map((el) => el.dataset.handoff);
                            },
                            watchQueue() {
                                const current = this.ids();
                                current.filter((id) => !this.known.includes(id)).forEach((id) => {
                                    this.ring('crm-handoff-' + id, 'Nueva conversación', 'Hay una persona esperando.');
                                });
                                this.known = current;
                            },
                            ring(tag, title, body) {
                                tag = String(tag || '');
                                if (tag === '' || this.seen.includes(tag)) return;
                                this.seen.push(tag);
                                const id = tag.replace(/^crm-(?:handoff|late)-/, '').split('-')[0];
                                if (id !== '' && !this.known.includes(id)) this.known.push(id);
                                if (@js((bool) ($incomingModal ?? false)) && /^crm-handoff-\d+(?:-(?!late$|late_mine$|stale$|follow_up$|relay$)[a-z_0-9-]+)?$/.test(tag)) return;
                                this.incomingId = id;
                                this.incomingTitle = title || 'Nueva conversación';
                                this.incomingBody = body || 'Hay una persona esperando.';
                                this.beep();
                                if (id !== '') this.$wire.announce(this.incomingTitle, this.incomingBody, id);
                                if (document.visibilityState !== 'visible' || !('Notification' in window) || Notification.permission !== 'granted') return;
                                try {
                                    new Notification(title || 'Nueva conversación', { body: body || '', tag, requireInteraction: true });
                                } catch (error) {}
                            },
                            beep() {
                                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                                if (!AudioCtx) return;
                                const ctx = this.audio || new AudioCtx();
                                this.audio = ctx;
                                ctx.resume().then(() => {
                                    const now = ctx.currentTime;
                                    [880, 1175].forEach((freq, index) => {
                                        const osc = ctx.createOscillator();
                                        const gain = ctx.createGain();
                                        const at = now + (index * 0.16);
                                        osc.frequency.value = freq;
                                        osc.connect(gain);
                                        gain.connect(ctx.destination);
                                        gain.gain.setValueAtTime(0.0001, at);
                                        gain.gain.exponentialRampToValueAtTime(0.08, at + 0.02);
                                        gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.18);
                                        osc.start(at);
                                        osc.stop(at + 0.2);
                                    });
                                }).catch(() => {});
                            }
                        }"
                        x-cloak
                        x-show="incomingTitle !== ''"
                        x-on:crm-late.window="ring(
                            'crm-late-' + $event.detail.id + '-' + $event.detail.since,
                            $event.detail.name + ' lleva más de ' + Math.round({{ $slaLateSeconds }} / 60) + ' min sin respuesta',
                            $event.detail.lane === 'open' ? 'Nadie lo ha tomado todavía.' : 'Te toca responder.'
                        )"
                    >
                        <button type="button" class="crm-arrived" x-on:click="if (incomingId !== '') $wire.select(incomingId); incomingTitle = ''">
                            <span class="crm-arrived-title" x-text="incomingTitle"></span>
                            <span class="crm-arrived-body" x-text="incomingBody"></span>
                        </button>
                    </div>

                    @if ($health['down'])
                        <div class="crm-health" role="alert">
                            <svg viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 5v4M8 11.5v.01M2 13.5L8 2.5l6 11H2z"/></svg>
                            <span>
                                <b>WhatsApp no responde{{ $health['since'] ? ' desde las '.\Illuminate\Support\Carbon::createFromTimestamp($health['since'])->timezone('America/Caracas')->format('H:i') : '' }}</b>
                                Lo que envíes queda en el hilo y se reintenta solo cada minuto. No hace falta escribirlo de nuevo.
                            </span>
                        </div>
                    @endif

                    <div class="crm-search" wire:ignore>
                        <input type="search" x-ref="search" x-model="q" placeholder="Buscar nombre, teléfono o mensaje" aria-label="Buscar en la cola" autocomplete="off" x-on:keydown.escape="q = ''; $el.blur()">
                        <span class="crm-kbd" aria-hidden="true">/</span>
                    </div>

                    <div class="crm-sum" role="group" aria-label="Filtrar la cola">
                        @foreach (['reply' => 'Te toca', 'open' => 'Sin tomar', 'waiting' => 'Esperando'] as $key => $label)
                            <button
                                type="button"
                                class="crm-sum-btn {{ $key === 'reply' && ($laneCount[$key] ?? 0) > 0 ? 'is-hot' : '' }}"
                                x-on:click="setFilter(@js($key))"
                                x-bind:aria-pressed="filter === @js($key)"
                                aria-pressed="false"
                                title="Mostrar solo «{{ $label }}». Otro clic muestra todo."
                            >{{ $label }}<b class="crm-num">{{ $laneCount[$key] ?? 0 }}</b></button>
                        @endforeach
                        <button type="button" class="crm-sum-btn" x-on:click="filter = 'all'" x-bind:aria-pressed="filter === 'all'" aria-pressed="true" title="Mostrar toda la cola">Todos<b class="crm-num">{{ $board['count'] }}</b></button>
                    </div>

                    @php
                        $usedLabels = [];
                        foreach ($rows as $labelRow) {
                            foreach ($labelRow['tags'] ?? [] as $label) {
                                $usedLabels[$label['id']] ??= [...$label, 'count' => 0];
                                $usedLabels[$label['id']]['count']++;
                            }
                        }
                        uasort($usedLabels, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
                    @endphp
                    @if ($usedLabels !== [])
                        <div class="crm-labels-bar" role="group" aria-label="Filtrar por etiqueta">
                            <small>Etiquetas</small>
                            @foreach ($usedLabels as $label)
                                <button
                                    type="button"
                                    class="crm-label crm-label-filter"
                                    style="--crm-label: {{ $label['hex'] }}"
                                    wire:key="label-filter-{{ $label['id'] }}"
                                    x-on:click="setTag(@js((string) $label['id']))"
                                    x-bind:aria-pressed="tag === @js((string) $label['id'])"
                                    aria-pressed="false"
                                    title="Mostrar solo «{{ $label['name'] }}». Otro clic muestra todo."
                                >{{ $label['name'] }}<b class="crm-num">{{ $label['count'] }}</b></button>
                            @endforeach
                            <button type="button" class="crm-link" x-cloak x-show="tag !== ''" x-on:click="tag = ''">Ver todas</button>
                        </div>
                    @else
                        {{-- La etiqueta filtrada ya no está en ninguna conversación de la cola: que no quede la lista vacía sin explicación. --}}
                        <div class="crm-labels-bar" x-cloak x-show="tag !== ''">
                            <small>Ninguna conversación tiene esa etiqueta ahora.</small>
                            <button type="button" class="crm-link" x-on:click="tag = ''">Ver todas</button>
                        </div>
                    @endif


                    <div class="crm-next">
                        <button type="button" class="crm-btn is-primary" wire:click="takeNext" wire:loading.attr="disabled" wire:target="takeNext,take" data-next title="Toma el caso que más espera: primero lo marcado para ti, luego lo libre">
                            <span wire:loading.remove wire:target="takeNext">Tomar el siguiente</span>
                            <span wire:loading.remove wire:target="takeNext" class="crm-kbd" aria-hidden="true">N</span>
                            <span wire:loading wire:target="takeNext" class="crm-spin" aria-hidden="true"></span>
                            <span wire:loading wire:target="takeNext">Tomando…</span>
                        </button>
                        @if ($capacity > 0)
                            <span class="crm-load {{ $activeCount >= $capacity ? 'is-full' : '' }}" title="Casos que tienes en atención y el tope por analista">{{ $activeCount }}/{{ $capacity }} en atención</span>
                        @endif
                        @if ($supervisionUrl)
                            <a class="crm-link" href="{{ $supervisionUrl }}" wire:navigate>Supervisión</a>
                        @endif
                    </div>
                </div>

                <div class="crm-list">
                    @foreach ($lanes as $lane)
                        @php
                            $laneRows = $lane['rows'];
                            $dot = match (true) {
                                $laneRows === [] => 'is-calm',
                                $lane['key'] === 'reply' => 'is-hot',
                                $lane['key'] === 'open' => 'is-warm',
                                default => 'is-quiet',
                            };
                        @endphp
                        <div
                            class="crm-lane {{ $laneRows === [] ? 'is-empty' : '' }}"
                            data-lane="{{ $lane['key'] }}"
                            wire:key="lane-{{ $lane['key'] }}"
                            x-show="filter === 'all' || filter === @js($lane['key'])"
                        >
                            <div class="crm-lane-head" title="{{ $lane['hint'] }}">
                                <span class="crm-lane-dot {{ $dot }}" aria-hidden="true"></span>
                                <span class="crm-lane-label">{{ $lane['label'] }}</span>
                                @if ($laneRows === [])
                                    <span class="crm-lane-empty">{{ $lane['empty'] }}</span>
                                @else
                                    @if (in_array($lane['key'], ['reply', 'open'], true))
                                        <span class="crm-lane-late" x-cloak x-show="now && lateRows(@js($lane['key'])).length > 0" x-text="lateRows(@js($lane['key'])).length + ' tarde'"></span>
                                    @endif
                                    <span class="crm-lane-n crm-num">{{ count($laneRows) }}</span>
                                @endif
                            </div>
                            @foreach ($laneRows as $row)
                                @php
                                    $lane_ = $lane['key'];
                                    $selected = $case !== null && $case['handoff_id'] === $row['handoff_id'];
                                    $forViewer = ! $row['taken'] && $viewer !== null && $row['assigned_to'] === $viewer;
                                    $since = $row['waiting_since'] ?? 'null';
                                    $oursLast = is_int($row['last_reply_at'] ?? null) && (! is_int($row['waiting_since']) || $row['last_reply_at'] >= $row['waiting_since']);
                                    $hot = in_array($lane_, ['reply', 'open'], true);
                                @endphp
                                <button
                                    type="button"
                                    wire:key="handoff-{{ $row['handoff_id'] }}"
                                    data-handoff="{{ $row['handoff_id'] }}"
                                    data-find="{{ $row['name'] }} {{ $row['phone_label'] }} {{ ($row['lid'] ?? false) ? $row['phone'] : '' }} {{ $row['last_line'] }} {{ implode(' ', array_column($row['tags'] ?? [], 'name')) }}"
                                    data-tags=",{{ implode(',', array_column($row['tags'] ?? [], 'id')) }},"
                                    data-assigned="{{ $row['assigned_to'] ?? '' }}"
                                    data-taker="{{ $row['taken_by'] ?? '' }}"
                                    data-since="{{ $row['waiting_since'] ?? '' }}"
                                    data-name="{{ $row['name'] }}"
                                    wire:click="select('{{ $row['handoff_id'] }}')"
                                    class="crm-row {{ $selected ? 'is-selected' : '' }}"
                                    @if ($selected) aria-current="true" @endif
                                    x-show="visible($el)"
                                    x-bind:class="now && unread($el) && 'is-unread'"
                                >
                                    <span class="crm-av {{ $hot ? '' : 'is-quiet' }}" @if ($hot) x-bind:class="level({{ $since }}, false)" @endif aria-hidden="true">
                                        {{ $mark($row['name']) }}
                                        @if ($lane_ === 'waiting')
                                            <i class="crm-av-badge" title="Esperas al cliente"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="6"/><path d="M8 5v3l2 1.5"/></svg></i>
                                        @elseif ($forViewer)
                                            <i class="crm-av-badge is-for" title="Te lo pasaron"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 8h9M9 4.5L12.5 8 9 11.5"/></svg></i>
                                        @elseif ($hot)
                                            <i class="crm-av-badge is-late" x-cloak x-show="level({{ $since }}, false) === 'is-late'" title="Va tarde">!</i>
                                        @endif
                                    </span>
                                    <span class="crm-row-name">{{ $row['name'] }}</span>
                                    @if ($lane_ === 'waiting')
                                        <span class="crm-row-time" title="Tu último mensaje">{{ $hhmm($row['last_reply_at'] ?? null) }}</span>
                                    @elseif ($lane_ === 'others')
                                        <span class="crm-row-time">{{ $hhmm($row['waiting_since'] ?? null) }}</span>
                                    @else
                                        <span class="crm-row-time" title="Último mensaje del cliente">{{ $hhmm($row['waiting_since'] ?? null) }}</span>
                                    @endif
                                    <span class="crm-row-last" x-data="{ draft: draftOf(@js($row['handoff_id'])) }">
                                        <template x-if="draft !== '' && !$el.closest('.crm-row')?.classList.contains('is-selected')"><span><span class="crm-row-draft">Borrador:</span> <span x-text="draft"></span></span></template>
                                        <span x-show="draft === '' || $el.closest('.crm-row')?.classList.contains('is-selected')">
                                            @if ($oursLast && ($row['last_reply_text'] ?? null))
                                                <span class="crm-ticks" aria-hidden="true">✓✓</span> Tú: {{ $row['last_reply_text'] }}
                                            @else
                                                {{ $row['last_line'] }}
                                            @endif
                                        </span>
                                    </span>
                                    <span class="crm-row-tags">
                                        @if ($hot && $row['waiting_since'])
                                            <span class="crm-wait" x-bind:class="level({{ $since }}, false)" x-text="clock({{ $since }})" title="Tiempo esperando respuesta">{{ $row['waiting'] }}</span>
                                        @endif
                                        <span class="crm-tag is-area">{{ $row['area_label'] }}</span>
                                        @if ($row['line_label'] ?? null)
                                            <span class="crm-tag" title="Número por el que escribió el cliente">{{ $row['line_label'] }}</span>
                                        @endif
                                        @if ($lane_ === 'reply' && $row['taken'])
                                            <span class="crm-tag is-mine-soft">Atiendes tú</span>
                                        @endif
                                        @foreach ($row['tags'] ?? [] as $label)
                                            <span class="crm-label" style="--crm-label: {{ $label['hex'] }}" title="Etiqueta: {{ $label['name'] }}">{{ $label['name'] }}</span>
                                        @endforeach
                                        @if ($row['last_quote'] ?? null)
                                            <span class="crm-tag is-doc">{{ \Illuminate\Support\Str::limit(str_replace(' al año', '', $row['last_quote']), 34) }}</span>
                                        @endif
                                        @if ($row['follow_up_label'] ?? null)
                                            <span class="crm-tag is-follow {{ $row['follow_up_due'] ? 'is-due' : '' }}" title="{{ $row['follow_up_note'] ?? 'Recordatorio' }}">{{ $row['follow_up_due'] ? 'Recordatorio vencido' : 'Recordar '.$row['follow_up_label'] }}</span>
                                        @endif
                                        @if ($lane_ === 'waiting')
                                            <span class="crm-row-quiet">Sin respuesta · <span x-text="ago({{ $row['last_reply_at'] ?? 'null' }})"></span></span>
                                        @elseif ($lane_ === 'others' && ($row['stale'] ?? false))
                                            <span class="crm-tag is-stale" title="El cliente escribió hace más de {{ $relayMinutes }} min y nadie le respondió">Sin respuesta +{{ $relayMinutes }} min</span>
                                        @elseif ($lane_ === 'others')
                                            <span class="crm-tag is-live">Lo atiende {{ $row['taken_by'] !== null ? 'otro analista' : 'el equipo' }}</span>
                                        @elseif ($forViewer)
                                            <span class="crm-tag is-for">Para ti</span>
                                        @elseif ($row['assignee'])
                                            <span class="crm-tag is-for">Para {{ $row['assignee'] }}</span>
                                        @endif
                                        <span class="crm-new" x-cloak x-show="now && unread($el.closest('.crm-row'))">Nuevo</span>
                                    </span>
                                    @if ($hot && $row['waiting_since'])
                                        <span class="crm-row-sla" aria-hidden="true"><i x-bind:class="level({{ $since }}, false)" x-bind:style="'width:' + Math.min(100, (waited({{ $since }}) / late) * 100) + '%'"></i></span>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    @endforeach

                    @if ($rows === [])
                        <p class="crm-q-hint">Cuando llegue una persona, aparece en <b>Sin tomar</b> y suena el aviso.</p>
                    @elseif (($laneCount['reply'] ?? 0) === 0 && ($laneCount['waiting'] ?? 0) > 0)
                        <p class="crm-q-hint">Cuando un cliente conteste, su caso sube a <b>Te toca responder</b>.</p>
                    @endif

                    @if ($rows !== [])
                        <p class="crm-empty" x-cloak x-show="q.trim() !== '' && [...$el.parentElement.querySelectorAll('.crm-row')].every((row) => !visible(row))">Ningún caso coincide con «<span x-text="q.trim()"></span>».</p>
                    @endif
                </div>

                @if ($board['count'] > count($rows))
                    <button type="button" class="crm-more" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">Ver más</button>
                @endif

                <div class="crm-list-foot">
                    <span class="crm-foot-status {{ $health['down'] ? 'is-down' : '' }}"><i aria-hidden="true"></i>{{ $health['down'] ? 'WhatsApp no responde' : 'WhatsApp conectado' }}</span>
                    <span class="crm-foot-keys" title="Atajos: J / K moverte · T tomar · R responder · Q cotizar · N siguiente · A adjuntar archivo · E emojis · D documentos · B borrador · F finalizar">
                        <span class="crm-kbd" aria-hidden="true">J</span><span class="crm-kbd" aria-hidden="true">K</span> atajos
                    </span>
                </div>
            </section>

            <section class="crm-pane crm-talk" aria-label="Conversación">
                <div class="crm-progress" wire:loading.delay wire:target="select,take,close,forceClose,release,moveTo,assignTo,loadMore,previewQuote,sendQuote"></div>

                @if ($case === null)
                    <p class="crm-empty">Elige a alguien de la cola. Arriba está quien lleva más tiempo esperando.</p>
                @else
                    @php
                        $caseSince = $case['waiting_since'] ?? 'null';
                        $caseHeld = $case['taken'] ? 'true' : 'false';
                    @endphp
                    <div class="crm-case-head">
                        <span class="crm-ring is-lg" x-bind:class="level({{ $caseSince }}, {{ $caseHeld }})" x-bind:style="ring({{ $caseSince }}, {{ $caseHeld }})" aria-hidden="true"><span>{{ $mark($case['name']) }}</span></span>
                        <div class="crm-case-who">
                            <div class="crm-case-line">
                                <h2 class="crm-case-name">{{ $case['name'] }}</h2>
                                @if ($mine)
                                    <span class="crm-chip-state is-mine" title="El bot ya no responde y el cliente ve tu nombre."><i aria-hidden="true"></i>Atiendes tú</span>
                                @elseif ($case['taken'])
                                    <span class="crm-chip-state is-live" title="El bot ya no responde a este número."><i aria-hidden="true"></i>Lo atiende {{ $case['taker'] ?: 'otro analista' }}</span>
                                @else
                                    <span class="crm-chip-state" x-bind:class="level({{ $caseSince }}, false)" title="SolIA sigue en la conversación mientras nadie lo toma.">
                                        <i aria-hidden="true"></i>
                                        @if ($case['waiting_since'])
                                            Sin tomar · <span class="crm-num" x-text="clock({{ $caseSince }})">{{ $case['waiting'] }}</span>
                                        @else
                                            Sin tomar
                                        @endif
                                    </span>
                                    @if ($case['assignee'])
                                        <span class="crm-chip-state is-for">Para {{ $case['assigned_to'] === $viewer ? 'ti' : $case['assignee'] }}</span>
                                    @endif
                                @endif
                            </div>
                            <div class="crm-case-chips">
                                <span class="crm-case-phone crm-num">{{ $case['phone_label'] }}</span>
                                <span class="crm-case-dot" aria-hidden="true">·</span>
                                <span class="crm-case-meta">Área {{ $case['area_label'] }}@if ($case['line_label'] ?? null) · Escribió a {{ $case['line_label'] }}@endif@if ($case['accepted_time'] ?? null) · Llegó a las {{ $case['accepted_time'] }}@endif</span>
                                @foreach ($case['tags'] ?? [] as $label)
                                    <span class="crm-label" style="--crm-label: {{ $label['hex'] }}" wire:key="case-label-{{ $case['handoff_id'] }}-{{ $label['id'] }}">{{ $label['name'] }}</span>
                                @endforeach
                                @if ($tagCatalog !== [])
                                    @php
                                        $caseLabelIds = array_column($case['tags'] ?? [], 'id');
                                        $caseLabelsFull = count($caseLabelIds) >= $tagMax;
                                    @endphp
                                    <span class="crm-menu-wrap" x-data="{ open: false }" x-on:keydown.escape.stop="open = false" x-on:click.outside="open = false" wire:key="case-labels-{{ $case['handoff_id'] }}">
                                        <button type="button" class="crm-label-add" x-on:click="open = !open" x-bind:aria-expanded="open" aria-haspopup="true" title="Poner o quitar etiquetas para ubicar esta conversación">
                                            <svg viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M2.5 8.6V3.5a1 1 0 011-1h5.1l5 5a1 1 0 010 1.4l-4.7 4.7a1 1 0 01-1.4 0z"/><circle cx="5.5" cy="5.5" r="1"/></svg>
                                            {{ $caseLabelIds === [] ? 'Etiquetar' : 'Etiquetas' }}
                                        </button>
                                        <div class="crm-menu crm-label-menu" x-cloak x-show="open" x-transition.origin.top.left role="menu" aria-label="Etiquetas de la conversación">
                                            <small>Toca para poner o quitar. Hasta {{ $tagMax }} por conversación; las ve todo el equipo.</small>
                                            @foreach ($tagCatalog as $label)
                                                @php $checked = in_array($label['id'], $caseLabelIds, true); @endphp
                                                <button
                                                    type="button"
                                                    role="menuitemcheckbox"
                                                    aria-checked="{{ $checked ? 'true' : 'false' }}"
                                                    style="--crm-label: {{ $label['hex'] }}"
                                                    wire:key="case-label-opt-{{ $case['handoff_id'] }}-{{ $label['id'] }}"
                                                    wire:click="toggleTag({{ $label['id'] }})"
                                                    wire:loading.attr="disabled"
                                                    wire:target="toggleTag"
                                                    @if (! $checked && $caseLabelsFull) disabled title="Ya tiene {{ $tagMax }} etiquetas: quita una para poner esta" @endif
                                                >
                                                    <span class="crm-label-check" aria-hidden="true">
                                                        @if ($checked)
                                                            <svg viewBox="0 0 16 16" width="11" height="11" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M3.5 8.5l3 3 6-7"/></svg>
                                                        @endif
                                                    </span>
                                                    <span class="crm-label">{{ $label['name'] }}</span>
                                                </button>
                                            @endforeach
                                        </div>
                                    </span>
                                @endif
                                @if ($case['follow_up_label'] ?? null)
                                    <span class="crm-tag is-follow {{ $case['follow_up_due'] ? 'is-due' : '' }}" title="{{ $case['follow_up_note'] ?? 'Recordatorio' }}">{{ $case['follow_up_due'] ? 'Recordatorio vencido' : 'Recordar '.$case['follow_up_label'] }}@if ($case['follow_up_note'] ?? null) · {{ \Illuminate\Support\Str::limit($case['follow_up_note'], 40) }}@endif</span>
                                @endif
                            </div>
                        </div>

                        <div class="crm-case-actions">
                            @if ($mine)
                                @if (! $quoteOpen)
                                    <button type="button" class="crm-hbtn" data-quote wire:click="openQuote" wire:loading.attr="disabled" wire:target="openQuote" title="Cotizar y enviar el PDF (Q)">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/><path d="M9 15h6"/></svg>
                                        Cotizar
                                    </button>
                                @endif
                                <button
                                    type="button"
                                    class="crm-hbtn"
                                    wire:loading.attr="disabled"
                                    wire:target="finish,release"
                                    x-on:click="$dispatch('crm-ask', {
                                        title: '¿Devuelves el caso al bot?',
                                        body: 'El cliente verá quién lo atendió y SolIA retomará la conversación.',
                                        label: 'Devolver al bot',
                                        action: 'release',
                                        outcome: true,
                                    })"
                                >
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 109-9"/><path d="M3 4v5h5"/></svg>
                                    Devolver a SolIA
                                </button>
                                <button
                                    type="button"
                                    class="crm-hbtn is-primary"
                                    data-finish
                                    wire:loading.attr="disabled"
                                    wire:target="finish,release"
                                    title="Finalizar conversación (F): el cliente recibe el mensaje de cierre"
                                    x-bind:disabled="finishing"
                                    x-on:click="$dispatch('crm-finish')"
                                >
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
                                    <span x-show="!finishing">Cerrar caso</span>
                                    <span x-cloak x-show="finishing">Cerrando…</span>
                                </button>
                            @elseif (! $case['taken'])
                                <button type="button" class="crm-hbtn" wire:click="showDestinations" wire:loading.attr="disabled" wire:target="showDestinations" title="Pasar a otro equipo: sale de esta bandeja">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 014-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 01-4 4H3"/></svg>
                                    Transferir
                                </button>
                                <button
                                    type="button"
                                    class="crm-hbtn"
                                    x-on:click="$dispatch('crm-ask', {
                                        title: '¿Cerrar este caso?',
                                        body: 'Sale de la bandeja. El cliente no recibe ningún mensaje y SolIA sigue en la conversación.',
                                        label: 'Cerrar el caso',
                                        action: 'close',
                                        outcome: true,
                                    })"
                                >
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
                                    Cerrar caso
                                </button>
                                <button type="button" class="crm-hbtn is-primary" wire:click="take" wire:loading.attr="disabled" wire:target="take" title="Tomar el caso (T)">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
                                    Tomar
                                </button>
                            @endif
                        </div>

                        <div class="crm-menu-wrap" x-data="{ open: false }" x-on:keydown.escape.stop="open = false" x-on:click.outside="open = false">
                            <button type="button" class="crm-icon-btn" x-on:click="open = !open" x-bind:aria-expanded="open" aria-haspopup="true" aria-label="Más acciones">
                                <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="8" r="1.4"/><circle cx="8" cy="8" r="1.4"/><circle cx="13" cy="8" r="1.4"/></svg>
                            </button>
                            <div class="crm-menu" x-cloak x-show="open" x-transition.origin.top.right role="menu" aria-label="Acciones del caso">
                                <button type="button" role="menuitem" x-on:click="open = false; $wire.toggleSummary()">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M2.5 4.5a2 2 0 012-2h7a2 2 0 012 2v5a2 2 0 01-2 2H7l-3 2.5v-2.5h0a2 2 0 01-1.5-2z"/></svg>
                                    <span class="crm-menu-text">
                                        <span>{{ $summaryOpen ? 'Ocultar chat con SolIA' : 'Ver chat con SolIA' }}</span>
                                        <small>{{ $summaryOpen ? 'Quitarlo del hilo' : 'Lo que habló antes de pasar el caso' }}</small>
                                    </span>
                                </button>
                                @if ($mine)
                                    <button type="button" role="menuitem" x-on:click="open = false; $wire.set('followUpOpen', true)">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="8" cy="8.5" r="5.5"/><path d="M8 5.5v3l2 1.5M3 2.5l2 1.5M13 2.5l-2 1.5"/></svg>
                                        <span class="crm-menu-text"><span>Recordarme…</span><small>El caso vuelve arriba a la hora que elijas</small></span>
                                    </button>
                                    @if ($case['follow_up_at'] ?? null)
                                        <button type="button" role="menuitem" x-on:click="open = false; $wire.clearFollowUp()">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                            <span class="crm-menu-text"><span>Quitar recordatorio</span><small>{{ $case['follow_up_label'] }}</small></span>
                                        </button>
                                    @endif
                                @endif
                                @if ($case['taken'] && ! $mine && $supervisor)
                                    <button type="button" role="menuitem" x-on:click="open = false; $wire.showRelayTargets()">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M3 8h9M9 4.5L12.5 8 9 11.5"/></svg>
                                        <span class="crm-menu-text"><span>Pasar a otro analista…</span><small>Supervisor · el bot sigue en pausa</small></span>
                                    </button>
                                @endif
                                @if (! $case['taken'])
                                    <button type="button" role="menuitem" x-on:click="open = false; $wire.showDestinations()">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M3 8h9M9 4.5L12.5 8 9 11.5"/></svg>
                                        <span class="crm-menu-text"><span>Pasar a otro equipo</span><small>Sale de esta bandeja</small></span>
                                    </button>
                                    <button type="button" role="menuitem" x-on:click="open = false; $wire.showColleagues()">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="6" cy="5.5" r="2.5"/><path d="M1.5 13.5c.6-2.3 2.3-3.5 4.5-3.5s3.9 1.2 4.5 3.5M11 5h3.5M12.75 3.25v3.5"/></svg>
                                        <span class="crm-menu-text"><span>No puedo atender</span><small>Marcarlo para un compañero</small></span>
                                    </button>
                                    <hr>
                                    <button
                                        type="button"
                                        role="menuitem"
                                        class="is-danger"
                                        x-on:click="open = false; $dispatch('crm-ask', {
                                            title: '¿Cerrar este caso?',
                                            body: 'Sale de la bandeja. El cliente no recibe ningún mensaje y SolIA sigue en la conversación.',
                                            label: 'Cerrar el caso',
                                            action: 'close',
                                            outcome: true,
                                        })"
                                    >
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                        <span class="crm-menu-text"><span>Cerrar el caso…</span><small>SolIA sigue con el cliente</small></span>
                                    </button>
                                @else
                                    @if ($mine && $farmadocReady)
                                        <button type="button" role="menuitem" x-on:click="open = false; $wire.openFarmadoc()">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M6.2 2.5h3.6v3.7h3.7v3.6H9.8v3.7H6.2V9.8H2.5V6.2h3.7z"/></svg>
                                            <span class="crm-menu-text"><span>Derivar a Farmadoc…</span><small>Farmadoc le escribe al cliente · el caso se cierra aquí</small></span>
                                        </button>
                                    @endif
                                    <hr>
                                    <button
                                        type="button"
                                        role="menuitem"
                                        x-on:click="open = false; $dispatch('crm-finish')"
                                    >
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M3 8.5l3 3 7-7"/></svg>
                                        <span class="crm-menu-text"><span>Finalizar conversación</span><small>Envía el cierre al cliente · tecla F</small></span>
                                    </button>
                                    <button
                                        type="button"
                                        role="menuitem"
                                        class="is-danger"
                                        x-on:click="open = false; $dispatch('crm-ask', {
                                            title: '¿Devuelves el caso al bot?',
                                            body: 'El cliente verá quién lo atendió y SolIA retomará la conversación.',
                                            label: 'Devolver al bot',
                                            action: 'release',
                                            outcome: true,
                                        })"
                                    >
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M6 4.5L2.5 8 6 11.5M3 8h7.5a3 3 0 010 6H9"/></svg>
                                        <span class="crm-menu-text"><span>Devolver al bot…</span><small>SolIA retoma la conversación</small></span>
                                    </button>
                                @endif
                                @if ($forceCloser)
                                    <hr>
                                    <button
                                        type="button"
                                        role="menuitem"
                                        class="is-danger"
                                        x-on:click="open = false; $dispatch('crm-ask', {
                                            title: '¿Cierre forzado de esta conversación?',
                                            body: 'Sale de la bandeja aunque esté en atención, sin escribirle al cliente ni esperar a WhatsApp. Úsalo solo si WhatsApp falla y no se puede devolver ni finalizar. El historial se conserva y la razón queda en la auditoría.',
                                            label: 'Cerrar a la fuerza',
                                            action: 'force_close',
                                            reason: true,
                                        })"
                                    >
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M8 5v4M8 11.5v.01M2 13.5L8 2.5l6 11H2z"/></svg>
                                        <span class="crm-menu-text"><span>Cierre forzado…</span><small>SUPERADMIN · sin pasar por WhatsApp</small></span>
                                    </button>
                                @endif
                            </div>
                        </div>
                        <button type="button" class="crm-hbtn is-icon" x-on:click="toggleSide()" x-bind:aria-expanded="sideOpen" aria-label="Mostrar u ocultar el panel del cliente" title="Panel del cliente">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M15 4v16"/></svg>
                        </button>
                    </div>

                    <div class="crm-solia-card" wire:key="solia-card-{{ $case['handoff_id'] }}">
                        <span class="crm-solia-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/></svg></span>
                        <div class="crm-solia-text">
                            <b>SolIA te pasó este caso · {{ \Illuminate\Support\Str::limit($context['motivo'] ?? 'sin motivo', 80) }}</b>
                            @if ($context['necesidad'] ?? null)
                                <span>{{ $context['necesidad'] }}</span>
                            @elseif ($copilot['summary'] ?? null)
                                <span>{{ \Illuminate\Support\Str::limit($copilot['summary'], 260) }}</span>
                            @endif
                            @if ($context['quote_control'] ?? null)
                                <span class="crm-num">Propuesta de SolIA: {{ $context['quote_control'] }}@if ($context['quote_total'] ?? null) · {{ $currency }} {{ $context['quote_total'] }}@endif</span>
                            @endif
                        </div>
                    </div>

                    @if ($case['lid_blocked'] ?? false)
                        <div class="crm-lid-alert" role="alert" wire:key="lid-{{ $case['handoff_id'] }}">
                            <svg viewBox="0 0 16 16" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 5v4M8 11.5v.01M2 13.5L8 2.5l6 11H2z"/></svg>
                            <div>
                                <b>No se le puede responder desde la bandeja.</b>
                                Este cliente escribió con un identificador privado de WhatsApp, no con su número de teléfono, y WhatsApp no entrega mensajes a ese identificador: lo que escribas aparecerá como «No se envió».
                                @if ($forceCloser)
                                    Contáctalo por otra vía si hace falta y cierra la conversación con <b>Cierre forzado</b> (menú «⋯»).
                                @else
                                    Contáctalo por otra vía si hace falta y pide a un SUPERADMIN que cierre la conversación.
                                @endif
                            </div>
                        </div>
                    @endif

                    @if ($case['taken'] && ! $mine && (($case['stale'] ?? false) || $supervisor))
                        <div class="crm-relay" wire:key="relay-{{ $case['handoff_id'] }}">
                            <p class="crm-hint">
                                @if ($case['stale'] ?? false)
                                    <b>El cliente espera hace más de {{ $relayMinutes }} min sin respuesta.</b> Puedes tomar el relevo: el bot sigue en pausa y al cliente le llega un aviso del cambio.
                                @else
                                    Lo atiende {{ $case['taker'] ?: 'otro analista' }}. Como supervisor puedes pasarlo a otra persona.
                                @endif
                            </p>
                            @if ($case['stale'] ?? false)
                                <button
                                    type="button"
                                    class="crm-btn is-primary"
                                    x-on:click="ask({
                                        title: '¿Tomas el relevo de este caso?',
                                        body: @js('Pasa a tu nombre. '.($case['taker'] ?: 'Quien lo atendía').' deja de tenerlo y el cliente recibe un aviso de que ahora lo atiendes tú.'),
                                        label: 'Tomar el relevo',
                                        danger: false,
                                        run: () => $wire.relay(),
                                    })"
                                >Tomar el relevo</button>
                            @endif
                            @if ($supervisor)
                                <button type="button" class="crm-btn" wire:click="showRelayTargets" wire:loading.attr="disabled" wire:target="showRelayTargets">Pasar a…</button>
                            @endif
                        </div>
                        @if ($relayOpen)
                            <div class="crm-relay crm-pass-list">
                                <p class="crm-hint">¿A quién se lo pasas?</p>
                                @forelse ($relayTargets as $target)
                                    <button
                                        type="button"
                                        class="crm-btn"
                                        wire:key="relay-target-{{ $target['id'] }}"
                                        title="{{ $target['state'] }}"
                                        x-on:click="ask({
                                            title: @js('¿Se lo pasas a '.$target['name'].'?'),
                                            body: @js('Pasa a '.$target['name'].' ('.$target['state'].'). El bot sigue en pausa y el cliente recibe un aviso del cambio.'),
                                            label: 'Pasar el caso',
                                            danger: false,
                                            run: () => $wire.relayTo({{ (int) $target['id'] }}),
                                        })"
                                    >{{ $target['name'] }} · <small>{{ $target['state'] }}</small></button>
                                @empty
                                    <p class="crm-hint">No hay otro analista en este departamento.</p>
                                @endforelse
                            </div>
                        @endif
                    @endif

                    <div class="crm-offline" wire:offline role="status">
                        <span class="crm-spin" aria-hidden="true"></span>
                        Sin conexión. Reintentando… lo que escribas se conserva.
                    </div>

                    <div class="crm-stream" x-ref="stream" aria-live="polite">
                        <p class="crm-event is-start">
                            SolIA lo pasó{{ $case['accepted_time'] ? ' a las '.$case['accepted_time'] : '' }} ·
                            <button type="button" class="crm-link" wire:click="toggleSummary" wire:loading.attr="disabled" wire:target="toggleSummary,openSummary">{{ $summaryOpen ? 'Ocultar la charla con SolIA' : 'Ver la charla con SolIA' }}</button>
                        </p>

                        @if ($copilot['handover'] ?? null)
                            <div class="crm-card-event" role="note">
                                <span class="crm-sol-k">Transferido</span>
                                <span><b>{{ $copilot['handover']['label'] }}</b> · <span class="crm-num">{{ $copilot['handover']['time'] }}</span></span>
                                @if (! $case['taken'] && ($copilot['summary'] ?? null))
                                    <span class="crm-card-event-sub">{{ \Illuminate\Support\Str::limit($copilot['summary'], 220) }}</span>
                                @endif
                            </div>
                        @endif

                        @if ($summaryOpen)
                            <span class="crm-event">Conversación con SolIA</span>
                            @php $previous = null; @endphp
                            @forelse ($case['messages'] as $message)
                                @php
                                    $fromClient = $message['author'] === 'Cliente';
                                    $label = $message['author'] === 'Bot' ? 'SolIA' : $message['author'];
                                    $first = $previous !== $message['author'];
                                    $previous = $message['author'];
                                @endphp
                                <article id="crm-bot-{{ $loop->index }}" class="crm-bubble {{ $fromClient ? 'is-in' : 'is-out is-bot' }} {{ $first ? 'is-first' : '' }}" wire:key="bot-{{ $case['handoff_id'] }}-{{ $loop->index }}">
                                    @if ($first)
                                        <span class="crm-by {{ $fromClient ? '' : 'is-bot' }}">{{ $label }}</span>
                                    @endif
                                    <p>{{ $message['text'] }}</p>
                                    @if ($message['time'])
                                        <span class="crm-meta">{{ $message['time'] }}</span>
                                    @endif
                                </article>
                            @empty
                                <p class="crm-stream-note">El bot no envió el texto de la conversación.</p>
                            @endforelse
                        @endif

                        @if (! $case['taken'])
                            <span class="crm-event">Pidió hablar con una persona</span>
                            <article class="crm-bubble is-in is-first" wire:key="last-{{ $case['handoff_id'] }}">
                                <span class="crm-by">Cliente</span>
                                <p>{{ $case['last_line'] }}</p>
                            </article>
                        @else
                            <span class="crm-event">{{ $mine ? 'Tomaste el caso · el bot ya no responde' : 'En atención · el bot ya no responde' }}</span>
                            @php
                                $previous = null;
                                $lastDay = null;
                                $today = now()->timezone('America/Caracas')->toDateString();
                                $yesterday = now()->timezone('America/Caracas')->subDay()->toDateString();
                                $lastOutId = collect($case['attention'])->last(fn ($item) => ($item['delivery'] ?? '') !== '')['id'] ?? null;
                            @endphp
                            @forelse ($case['attention'] as $message)
                                @php
                                    $day = $message['day'] ?? null;
                                    $newDay = $day !== null && $day !== $lastDay;
                                    $lastDay = $day ?? $lastDay;
                                    $first = $newDay || $previous !== $message['role'];
                                    $previous = $message['role'];
                                    $quoteMeta = $message['document'] ? ($message['quote'] ?? null) : null;
                                @endphp
                                @if ($newDay)
                                    <span class="crm-day" wire:key="day-{{ $day }}">{{ $day === $today ? 'Hoy' : ($day === $yesterday ? 'Ayer' : \Illuminate\Support\Carbon::parse($day)->format('d/m/Y')) }}</span>
                                @endif
                                <article
                                    id="crm-msg-{{ \App\Support\CrmInbox\CrmInboxCopilot::anchorId($message['id']) }}"
                                    class="crm-bubble is-{{ $message['role'] }} {{ $first ? 'is-first' : '' }} {{ $message['status'] === 'failed' ? 'is-failed' : '' }} {{ $quoteMeta ? 'is-card' : '' }}"
                                    wire:key="att-{{ $message['id'] }}"
                                    @if ($quoteMeta) aria-label="{{ $message['text'] }}" @endif
                                >
                                    @if ($quoteMeta)
                                        <div class="crm-qcard-head">
                                            <span class="crm-doc">PDF</span>
                                            <b>Propuesta {{ $quoteMeta['control'] ?? '' }}</b>
                                        </div>
                                        <dl class="crm-qcard-body">
                                            @if (($quoteMeta['plan'] ?? '') !== '')
                                                <dt>Plan</dt>
                                                @php
                                                    $cardCoverages = array_values(array_filter((array) ($quoteMeta['coverages'] ?? [$quoteMeta['coverage'] ?? null]), 'is_numeric'));
                                                @endphp
                                                <dd>{{ $quoteMeta['plan'] }}@if ($cardCoverages !== []) · {{ $currency }} {{ implode(' · ', array_map(fn ($amount) => number_format((int) $amount, 0, ',', '.'), $cardCoverages)) }}@endif</dd>
                                            @endif
                                            @if (($quoteMeta['people'] ?? 0) > 0)
                                                <dt>Personas</dt>
                                                <dd>{{ $quoteMeta['people'] }}@if (($quoteMeta['ages'] ?? '') !== '') · {{ $quoteMeta['ages'] }} años @endif</dd>
                                            @endif
                                        </dl>
                                        <div class="crm-qcard-total">
                                            <b class="crm-num">{{ $currency }} {{ $quoteMeta['total'] ?? '' }}</b>
                                            <span>al año</span>
                                        </div>
                                        <span class="crm-meta">
                                            @if ($message['status'] === 'pending')
                                                <span>Enviando…</span>
                                            @elseif ($message['status'] === 'failed')
                                                <span class="is-failed">No se envió</span>
                                                <button type="button" class="crm-retry" wire:click="deliverReply('{{ $message['id'] }}')" wire:loading.attr="disabled" wire:target="deliverReply">Reintentar</button>
                                            @elseif ($message['status'] === 'sent')
                                                @include('filament.crm.partials.delivery-ticks', ['message' => $message, 'showLabel' => $message['id'] === $lastOutId])
                                            @endif
                                            <span>{{ $message['time'] }}</span>
                                        </span>
                                        @if ($mine && $message['status'] === 'sent')
                                            <button type="button" class="crm-qcard-action" wire:click="prefillQuote" wire:loading.attr="disabled" wire:target="prefillQuote">Ajustar y reenviar</button>
                                        @endif
                                    @else
                                        @if ($first || $message['role'] === 'note')
                                            <span class="crm-by">{{ $message['role'] === 'note' ? 'Nota interna · solo el equipo' : $message['author'] }}</span>
                                        @endif
                                        @if ($message['file'] ?? null)
                                            <span class="crm-doc">{{ $message['file']['type_label'] }}</span>
                                        @elseif ($message['document'] || ($message['library'] ?? null))
                                            <span class="crm-doc">PDF</span>
                                        @endif
                                        @if ($message['file'] ?? null)
                                            @include('filament.crm.partials.media-bubble', ['media' => $message['file'], 'sent' => true])
                                            @if (trim($message['caption'] ?? '') !== '')
                                                <p>{{ $message['caption'] }}</p>
                                            @endif
                                        @elseif ($message['media'] ?? null)
                                            @include('filament.crm.partials.media-bubble', ['media' => $message['media']])
                                            @if (trim($message['text']) !== '')
                                                <p>{{ $message['text'] }}</p>
                                            @endif
                                        @elseif ($message['library'] ?? null)
                                            <p class="crm-libcard"><span><b>{{ $message['library']['title'] }}</b>@if ($message['library']['filename'] !== '')<br><small class="crm-hint">{{ $message['library']['filename'] }}</small>@endif</span></p>
                                        @else
                                            <p>{{ $message['text'] }}</p>
                                        @endif
                                        <span class="crm-meta">
                                            @if ($message['status'] === 'pending')
                                                <span>Enviando…</span>
                                            @elseif ($message['status'] === 'failed')
                                                <span class="is-failed">No se envió</span>
                                                <button type="button" class="crm-retry" wire:click="deliverReply('{{ $message['id'] }}')" wire:loading.attr="disabled" wire:target="deliverReply">Reintentar</button>
                                            @elseif ($message['role'] === 'out' && $message['status'] === 'sent')
                                                @include('filament.crm.partials.delivery-ticks', ['message' => $message, 'showLabel' => $message['id'] === $lastOutId])
                                            @endif
                                            @if ($message['time'])
                                                <span>{{ $message['time'] }}</span>
                                            @endif
                                        </span>
                                    @endif
                                </article>
                            @empty
                                <p class="crm-stream-note">Cuando la persona escriba de nuevo, la frase aparece aquí.</p>
                            @endforelse
                        @endif
                    </div>

                    @if (! $case['taken'])
                        <div class="crm-foot">
                            <div class="crm-decide">
                                <button type="button" class="crm-btn is-primary" data-take wire:click="take" wire:loading.attr="disabled" wire:target="take" x-bind:disabled="taking">
                                    <span wire:loading.remove wire:target="take">Tomar el caso</span>
                                    <span wire:loading.remove wire:target="take" class="crm-kbd" aria-hidden="true">T</span>
                                    <span wire:loading wire:target="take" class="crm-spin" aria-hidden="true"></span>
                                    <span wire:loading wire:target="take">Tomando…</span>
                                </button>
                                <p class="crm-hint">El bot se pausa y el cliente ve tu nombre.</p>
                                <div class="crm-links">
                                    <button type="button" class="crm-link" wire:click="showDestinations" wire:loading.attr="disabled" wire:target="showDestinations">Pasar a otro equipo</button>
                                    <button type="button" class="crm-link" wire:click="showColleagues" wire:loading.attr="disabled" wire:target="showColleagues">No puedo atender</button>
                                </div>
                            </div>

                            @if ($colleaguesOpen)
                                <div class="crm-pass-list">
                                    <p class="crm-hint">¿A quién se lo pasas?</p>
                                    @forelse ($colleagues as $colleague)
                                        <button
                                            type="button"
                                            class="crm-btn"
                                            wire:key="colleague-{{ $colleague['id'] }}"
                                            x-on:click="ask({
                                                title: @js('¿Se lo pasas a '.$colleague['name'].'?'),
                                                body: @js('El caso sigue en la cola, marcado para '.$colleague['name'].'. El cliente no recibe ningún mensaje.'),
                                                label: 'Pasar el caso',
                                                danger: false,
                                                run: () => $wire.assignTo({{ (int) $colleague['id'] }}),
                                            })"
                                        >{{ $colleague['name'] }}</button>
                                    @empty
                                        <p class="crm-hint">No hay otro analista en este departamento.</p>
                                    @endforelse
                                </div>
                            @endif

                            @if ($destinationsOpen)
                                <div class="crm-pass-list">
                                    <p class="crm-hint">¿A qué equipo?</p>
                                    @foreach ($destinations as $destination)
                                        <button
                                            type="button"
                                            class="crm-btn"
                                            wire:key="destination-{{ $destination['area'] }}"
                                            x-on:click="ask({
                                                title: @js('¿Lo pasas a '.$destination['label'].'?'),
                                                body: @js('Sale de esta bandeja y entra en '.$destination['label'].'. El cliente no recibe ningún mensaje.'),
                                                label: 'Pasar el caso',
                                                danger: false,
                                                run: () => $wire.moveTo(@js($destination['area'])),
                                            })"
                                        >{{ $destination['label'] }}</button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @else
                        <div
                            class="crm-foot"
                            wire:key="composer-{{ $case['handoff_id'] }}"
                            x-data="{
                                sending: false,
                                chars: 0,
                                draftKey: @js('crm-draft-'.$case['handoff_id']),
                                replies: @js($quickReplies),
                                qr: { open: false, filter: '', index: 0, typed: false },
                                matches() {
                                    const needle = this.qr.filter.trim().toLocaleLowerCase();
                                    return this.replies.filter((reply) => needle === '' || reply.label.toLocaleLowerCase().includes(needle) || reply.text.toLocaleLowerCase().includes(needle));
                                },
                                openReplies(typed) {
                                    if (this.replies.length === 0) return;
                                    this.qr = { open: true, filter: '', index: 0, typed };
                                },
                                closeReplies() {
                                    this.qr.open = false;
                                },
                                watchSlash() {
                                    const value = this.$refs.draft.value;
                                    if (value.startsWith('/') && !value.includes('\n')) {
                                        if (!this.qr.open) this.openReplies(true);
                                        this.qr.filter = value.slice(1);
                                        this.qr.index = 0;
                                    } else if (this.qr.open && this.qr.typed) {
                                        this.closeReplies();
                                    }
                                },
                                docs: { open: false, sending: false },
                                file: { state: 'idle', name: '', size: '', label: '', progress: 0, preview: '', error: '', caption: '' },
                                dragging: false,
                                fileMax: @js(\App\Support\CrmInbox\CrmOutgoingFile::maxBytes()),
                                fileTypes: ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx'],
                                human(bytes) {
                                    return bytes >= 1048576 ? (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
                                },
                                fileExt() {
                                    const ext = (this.file.name.split('.').pop() || '').toLowerCase();
                                    return ext.length > 0 && ext.length <= 4 ? ext : 'doc';
                                },
                                fileStatus() {
                                    if (this.file.state === 'uploading') return 'Subiendo… ' + this.file.progress + ' %';
                                    if (this.file.state === 'sending') return 'Enviando al cliente…';
                                    if (this.file.state === 'error') return 'No se puede enviar';
                                    return [this.file.label, this.file.size].filter(Boolean).join(' · ');
                                },
                                pickFile() {
                                    if (this.file.state === 'uploading' || this.file.state === 'sending' || !this.$refs.fileInput) return;
                                    this.$refs.fileInput.click();
                                },
                                fileChosen(event) {
                                    const chosen = event.target.files && event.target.files[0];
                                    event.target.value = '';
                                    if (chosen) this.uploadFile(chosen);
                                },
                                dropFile(event) {
                                    this.dragging = false;
                                    const dropped = event.dataTransfer && event.dataTransfer.files;
                                    if (!dropped || dropped.length === 0) return;
                                    if (dropped.length > 1) { this.fileError('Envía un archivo a la vez.', ''); return; }
                                    this.uploadFile(dropped[0]);
                                },
                                pasteFile(event) {
                                    const pasted = event.clipboardData && event.clipboardData.files;
                                    if (!pasted || pasted.length === 0) return;
                                    event.preventDefault();
                                    this.uploadFile(pasted[0]);
                                },
                                fileError(message, name) {
                                    this.revokePreview();
                                    this.file = { state: 'error', name: name || this.file.name || 'Archivo', size: '', label: '', progress: 0, preview: '', error: message, caption: this.file.caption };
                                },
                                revokePreview() {
                                    if (this.file.preview) { try { URL.revokeObjectURL(this.file.preview) } catch (error) {} }
                                },
                                uploadFile(chosen) {
                                    if (this.file.state === 'uploading' || this.file.state === 'sending') return;
                                    const ext = (chosen.name.split('.').pop() || '').toLowerCase();
                                    if (!this.fileTypes.includes(ext)) { this.fileError('Ese tipo de archivo no se puede enviar. Usa PDF, imagen (JPG, PNG, WebP), Word o Excel.', chosen.name); return; }
                                    if (chosen.size === 0) { this.fileError('El archivo está vacío.', chosen.name); return; }
                                    if (chosen.size > this.fileMax) { this.fileError('El archivo pesa ' + this.human(chosen.size) + '. El máximo es ' + this.human(this.fileMax) + '.', chosen.name); return; }
                                    this.revokePreview();
                                    const preview = ['jpg', 'jpeg', 'png', 'webp'].includes(ext) ? URL.createObjectURL(chosen) : '';
                                    this.file = { state: 'uploading', name: chosen.name, size: this.human(chosen.size), label: '', progress: 0, preview, error: '', caption: this.file.caption };
                                    this.$wire.upload('outgoingFile', chosen, async () => {
                                        let result = null;
                                        try { result = await this.$wire.checkOutgoingFile() } catch (error) {}
                                        if (this.file.state !== 'uploading') return;
                                        if (result && result.ok) {
                                            Object.assign(this.file, { state: 'ready', name: result.name, size: result.size, label: result.label, progress: 100 });
                                            this.$nextTick(() => this.$refs.fileCaption && this.$refs.fileCaption.focus());
                                        } else {
                                            this.fileError(result && result.message ? result.message : 'No se pudo revisar el archivo. Vuelve a intentarlo.', chosen.name);
                                        }
                                    }, () => {
                                        if (this.file.state === 'uploading') this.fileError('No se pudo subir el archivo. Vuelve a intentarlo; si se repite, avisa a soporte.', chosen.name);
                                    }, (event) => {
                                        this.file.progress = Math.min(99, Math.round(event.detail.progress || 0));
                                    });
                                },
                                async sendFile() {
                                    if (this.file.state !== 'ready') return;
                                    const replyId = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : '';
                                    if (replyId === '') return;
                                    const caption = (this.file.caption || '').trim();
                                    if (caption.length > 1024) { this.fileError('El texto admite hasta 1024 caracteres.', this.file.name); return; }
                                    this.file.state = 'sending';
                                    let staged = false;
                                    try { staged = await this.$wire.sendFile(replyId, caption) } catch (error) {}
                                    if (staged) { this.resetFile(); return; }
                                    this.$wire.discardOutgoingFile();
                                    this.resetFile();
                                },
                                cancelFile() {
                                    if (this.file.state === 'sending') return;
                                    if (this.file.state === 'uploading') { try { this.$wire.cancelUpload('outgoingFile') } catch (error) {} }
                                    if (this.file.state !== 'idle' && this.file.state !== 'error') this.$wire.discardOutgoingFile();
                                    this.resetFile();
                                },
                                resetFile() {
                                    this.revokePreview();
                                    this.file = { state: 'idle', name: '', size: '', label: '', progress: 0, preview: '', error: '', caption: '' };
                                },
                                pick(reply) {
                                    if (!reply) return;
                                    if (this.qr.typed) this.$refs.draft.value = '';
                                    this.closeReplies();
                                    this.insert(reply.text);
                                    if (reply.id) this.$wire.countReply(reply.id);
                                },
                                async sendDocument(id) {
                                    if (this.docs.sending) return;
                                    const replyId = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : '';
                                    if (replyId === '') return;
                                    this.docs = { open: false, sending: true };
                                    try { await this.$wire.sendDocument(replyId, id) } finally { this.docs.sending = false }
                                },
                                repliesKey(event) {
                                    if (!this.qr.open) return false;
                                    const list = this.matches();
                                    if (event.key === 'ArrowDown') { event.preventDefault(); this.qr.index = Math.min(list.length - 1, this.qr.index + 1); return true; }
                                    if (event.key === 'ArrowUp') { event.preventDefault(); this.qr.index = Math.max(0, this.qr.index - 1); return true; }
                                    if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); this.pick(list[this.qr.index]); return true; }
                                    if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); this.closeReplies(); return true; }
                                    return false;
                                },
                                restore() {
                                    try {
                                        const saved = sessionStorage.getItem(this.draftKey) || '';
                                        if (saved !== '' && this.$refs.draft.value === '') this.$refs.draft.value = saved;
                                    } catch (error) {}
                                    this.chars = this.$refs.draft.value.length;
                                },
                                remember() {
                                    try {
                                        const value = this.$refs.draft.value;
                                        value === '' ? sessionStorage.removeItem(this.draftKey) : sessionStorage.setItem(this.draftKey, value);
                                    } catch (error) {}
                                },
                                grow() {
                                    const field = this.$refs.draft;
                                    if (!field) return;
                                    const max = 200;
                                    field.style.height = 'auto';
                                    const full = field.scrollHeight;
                                    field.style.overflowY = full > max ? 'auto' : 'hidden';
                                    field.style.height = Math.min(Math.max(full, 36), max) + 'px';
                                },
                                insert(text) {
                                    const field = this.$refs.draft;
                                    field.value = field.value.trim() === '' ? text : field.value.replace(/\s+$/, '') + ' ' + text;
                                    this.chars = field.value.length;
                                    this.remember();
                                    this.grow();
                                    field.focus();
                                },
                                clear() {
                                    this.$refs.draft.value = '';
                                    this.chars = 0;
                                    this.remember();
                                    this.grow();
                                },
                                async submit() {
                                    if (this.sending) return;
                                    const field = this.$refs.draft;
                                    const text = (field.value || '').trim();
                                    if (text === '' || text.length > 2000) return;
                                    const id = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : '';
                                    if (id === '') return;
                                    this.sending = true;
                                    this.clear();
                                    try {
                                        await this.$wire.stageReply(id, text);
                                        await this.$wire.deliverReply(id);
                                    } finally {
                                        this.sending = false;
                                    }
                                },
                                async note() {
                                    if (this.sending) return;
                                    const field = this.$refs.draft;
                                    const text = (field.value || '').trim();
                                    if (text === '' || text.length > 2000) return;
                                    this.sending = true;
                                    this.clear();
                                    try {
                                        await this.$wire.saveNote(text);
                                    } finally {
                                        this.sending = false;
                                    }
                                }
                            }"
                            x-init="$nextTick(() => { restore(); grow(); $refs.draft && $refs.draft.focus() })"
                            x-on:crm-insert.window="insert($event.detail.text)"
                            x-on:crm-docs.window="docs.open = !docs.open"
                            @if ($mine)
                                x-on:crm-attach.window="pickFile()"
                                x-on:dragover.prevent="if ($event.dataTransfer && [...$event.dataTransfer.types].includes('Files')) dragging = true"
                                x-on:dragleave.self="dragging = false"
                                x-on:drop.prevent="dropFile($event)"
                                x-bind:class="dragging && 'is-dragging'"
                            @endif
                            x-on:crm-draft.window="$refs.draftBtn && $refs.draftBtn.click()"
                        >
                            @if ($farmadocOpen && $mine && $farmadocDraft)
                                <div
                                    class="crm-follow-form crm-fd-form"
                                    wire:key="farmadoc-{{ $case['handoff_id'] }}"
                                    x-data="{
                                        reason: '',
                                        other: '',
                                        note: @js($farmadocDraft['note']),
                                        files: @js(array_column($farmadocDraft['files'], 'id')),
                                        sending: false,
                                        ready() { return this.reason !== '' && (this.reason !== 'otro' || this.other.trim().length >= 3) && this.note.length <= {{ \App\Support\CrmInbox\CrmFarmadocReferral::NOTE_MAX }}; },
                                        send() {
                                            if (!this.ready() || this.sending) return;
                                            ask({
                                                title: '¿Derivas el caso a Farmadoc?',
                                                body: 'Farmadoc recibe el caso' + (this.files.length ? ' con ' + this.files.length + ' archivo(s)' : '') + ', el cliente recibe su número y el caso se cierra aquí.',
                                                label: 'Derivar a Farmadoc',
                                                danger: false,
                                                run: async () => { this.sending = true; try { await $wire.referToFarmadoc(this.reason, this.other, this.note, this.files) } finally { this.sending = false } },
                                            });
                                        },
                                    }"
                                    role="group"
                                    aria-label="Derivar a Farmadoc"
                                >
                                    <div class="crm-quote-top">
                                        <b>Derivar a Farmadoc</b>
                                        <span class="crm-hint">Pasa a la Bandeja WhatsApp de Farmadoc, que le escribe al cliente desde su número.</span>
                                        <button type="button" class="crm-icon-btn is-sm" wire:click="closeFarmadoc" aria-label="Cerrar" title="Cerrar">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                        </button>
                                    </div>
                                    <div class="crm-fd-field">
                                        <span class="crm-fd-label">Motivo <i aria-hidden="true">*</i></span>
                                        <div class="crm-follow-presets" role="radiogroup" aria-label="Motivo de la derivación">
                                            @foreach ($farmadocReasons as $key => $label)
                                                <button type="button" class="crm-btn" role="radio" wire:key="fd-reason-{{ $key }}" x-bind:class="reason === @js($key) && 'is-primary'" x-bind:aria-checked="reason === @js($key)" x-on:click="reason = @js($key); $nextTick(() => reason === 'otro' && $refs.fdOther && $refs.fdOther.focus())">{{ $label }}</button>
                                            @endforeach
                                        </div>
                                        <input type="text" x-ref="fdOther" x-cloak x-show="reason === 'otro'" x-model="other" maxlength="{{ \App\Support\CrmInbox\CrmFarmadocReferral::OTHER_MAX }}" placeholder="¿Por qué lo pasas a Farmadoc?" aria-label="Motivo">
                                    </div>
                                    <label class="crm-fd-field">
                                        <span class="crm-fd-label">Nota para Farmadoc <small class="crm-hint">Ya trae lo que se sabe del caso. Edítala si hace falta.</small></span>
                                        <textarea rows="5" x-model="note" maxlength="{{ \App\Support\CrmInbox\CrmFarmadocReferral::NOTE_MAX }}" aria-label="Nota para Farmadoc"></textarea>
                                        <small class="crm-hint crm-num" x-show="note.length > 3000" x-text="note.length + ' / {{ \App\Support\CrmInbox\CrmFarmadocReferral::NOTE_MAX }}'"></small>
                                    </label>
                                    @if ($farmadocDraft['name'] !== '' || $farmadocDraft['document'] !== '')
                                        <p class="crm-hint">Cliente: <b>{{ $farmadocDraft['name'] !== '' ? $farmadocDraft['name'] : 'sin nombre' }}</b>@if ($farmadocDraft['document'] !== '') · Cédula {{ $farmadocDraft['document'] }}@endif</p>
                                    @endif
                                    <div class="crm-fd-field">
                                        <span class="crm-fd-label">Archivos del cliente para su expediente en Farmadoc</span>
                                        @forelse ($farmadocDraft['files'] as $file)
                                            <label class="crm-fd-file" wire:key="fd-file-{{ $file['id'] }}">
                                                <input type="checkbox" value="{{ $file['id'] }}" x-model.number="files">
                                                <span><b>{{ $file['name'] }}</b> <small class="crm-hint">{{ $file['type_label'] }} · {{ $file['size'] }} · {{ $file['time'] }}</small></span>
                                            </label>
                                        @empty
                                            <p class="crm-hint">El cliente no envió imágenes ni PDF en esta conversación.</p>
                                        @endforelse
                                        @foreach ($farmadocDraft['skipped'] as $skipped)
                                            <p class="crm-hint">No se envía «{{ $skipped['name'] }}»: {{ $skipped['why'] }}.</p>
                                        @endforeach
                                    </div>
                                    <div class="crm-fd-preview">
                                        <span class="crm-fd-label">El cliente recibirá</span>
                                        <p>{{ $farmadocDraft['message'] }}</p>
                                    </div>
                                    <div class="crm-follow-row crm-fd-actions">
                                        <button type="button" class="crm-btn" wire:click="closeFarmadoc">Cancelar</button>
                                        <button type="button" class="crm-btn is-primary" x-on:click="send()" x-bind:disabled="!ready() || sending">
                                            <span x-show="!sending">Derivar a Farmadoc</span>
                                            <span x-cloak x-show="sending">Derivando…</span>
                                        </button>
                                    </div>
                                    <p class="crm-hint" x-show="reason === ''">Elige el motivo para continuar.</p>
                                </div>
                            @endif

                            @if ($followUpOpen && $mine)
                                <div class="crm-follow-form" wire:key="follow-{{ $case['handoff_id'] }}" x-data="{ at: '', note: '' }">
                                    <div class="crm-quote-top">
                                        <b>Recordarme</b>
                                        <span class="crm-hint">El caso vuelve a «Te toca responder» y te llega un aviso.</span>
                                        <button type="button" class="crm-icon-btn is-sm" wire:click="$set('followUpOpen', false)" aria-label="Cerrar" title="Cerrar">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                        </button>
                                    </div>
                                    <div class="crm-follow-row">
                                        <input type="text" maxlength="200" x-model="note" placeholder="Para qué (opcional): llamar por la cédula, confirmar pago…" aria-label="Nota del recordatorio">
                                    </div>
                                    <div class="crm-follow-presets">
                                        @foreach ($followUpPresets as $value => $label)
                                            <button type="button" class="crm-btn" wire:key="follow-preset-{{ $value }}" x-on:click="$wire.setFollowUp(@js($value), note)" wire:loading.attr="disabled" wire:target="setFollowUp">{{ $label }}</button>
                                        @endforeach
                                    </div>
                                    <div class="crm-follow-row">
                                        <input type="datetime-local" x-model="at" aria-label="Fecha y hora del recordatorio">
                                        <button type="button" class="crm-btn is-primary" x-bind:disabled="at === ''" x-on:click="$wire.setFollowUp(at, note)" wire:loading.attr="disabled" wire:target="setFollowUp">Programar</button>
                                    </div>
                                </div>
                            @endif

                            @if ($suggestion)
                                <div class="crm-suggest" wire:key="suggest-{{ $case['handoff_id'] }}-{{ $suggestion['key'] }}" role="status">
                                    <span class="crm-sol">Sugerencia</span>
                                    <span class="crm-suggest-text">
                                        <b>{{ $suggestion['title'] }}</b>
                                        <span>Porque: {{ $suggestion['reason'] }}</span>
                                    </span>
                                    <span class="crm-suggest-actions">
                                        @if ($suggestion['action'] === 'quote')
                                            <button type="button" class="crm-btn is-primary" wire:click="useSuggestion('quote')" wire:loading.attr="disabled" wire:target="useSuggestion,prefillQuote">Cotizar con estos datos</button>
                                        @elseif ($suggestion['action'] === 'insert')
                                            <button type="button" class="crm-btn" x-on:click="insert(@js($suggestion['text'])); $wire.useSuggestion(@js($suggestion['key']))" title="{{ $suggestion['text'] }}">Usar este texto</button>
                                        @else
                                            <button type="button" class="crm-btn" x-on:click="$refs.draft.focus(); $wire.useSuggestion(@js($suggestion['key']))">Responder</button>
                                        @endif
                                        <button type="button" class="crm-link" wire:click="dismissSuggestion(@js($suggestion['key']))" wire:loading.attr="disabled" wire:target="dismissSuggestion">No aplica</button>
                                    </span>
                                </div>
                            @endif

                            @if ($quoteOpen)
                                <div class="crm-quote-form" wire:key="quote-{{ $case['handoff_id'] }}">
                                    <div class="crm-quote-top">
                                        <b>Cotizar</b>
                                        <span class="crm-hint">Lleno con lo que ya dijo el cliente. Revisa y calcula.</span>
                                        <button type="button" class="crm-icon-btn is-sm" wire:click="discardQuote" aria-label="Cerrar el cotizador" title="Cerrar">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                        </button>
                                    </div>
                                    <div class="crm-quote-grid">
                                        <label>Titular
                                            <input type="text" maxlength="80" wire:model="quoteHolder" placeholder="Nombre del titular" autocomplete="off">
                                        </label>
                                        <label>Edades
                                            <input type="text" wire:model="quoteAges" placeholder="25, 40, 8" inputmode="numeric" autocomplete="off">
                                        </label>
                                        <label>Plan
                                            <select wire:model.live="quotePlan">
                                                @foreach (\App\Support\CrmInbox\CrmInboxQuote::PLANS as $value => $label)
                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <button type="button" class="crm-btn is-primary" wire:click="previewQuote" wire:loading.attr="disabled" wire:target="previewQuote,sendQuote">
                                            <span wire:loading.remove wire:target="previewQuote">Calcular</span>
                                            <span wire:loading wire:target="previewQuote">Calculando…</span>
                                        </button>
                                        @if (isset(\App\Support\CrmInbox\CrmInboxQuote::COVERAGES[$quotePlan]))
                                            @php
                                                $planCoverages = array_map('strval', \App\Support\CrmInbox\CrmInboxQuote::COVERAGES[$quotePlan]);
                                            @endphp
                                            <fieldset class="crm-cov" wire:key="quote-coverages-{{ $quotePlan }}" x-data="{ all: @js($planCoverages) }">
                                                <legend>Coberturas <span x-text="$wire.quoteCoverages.length === 0 ? '· elige una o varias' : '· ' + $wire.quoteCoverages.length + ' de ' + all.length"></span></legend>
                                                <div class="crm-cov-list">
                                                    @foreach ($planCoverages as $amount)
                                                        <label class="crm-cov-chip" wire:key="quote-coverage-{{ $quotePlan }}-{{ $amount }}">
                                                            <input type="checkbox" wire:model="quoteCoverages" value="{{ $amount }}">
                                                            <span>{{ $currency }} {{ number_format((int) $amount, 0, ',', '.') }}</span>
                                                        </label>
                                                    @endforeach
                                                    <button type="button" class="crm-cov-all" x-on:click="$wire.quoteCoverages = $wire.quoteCoverages.length === all.length ? [] : [...all]" x-text="$wire.quoteCoverages.length === all.length ? 'Ninguna' : 'Todas'">Todas</button>
                                                </div>
                                            </fieldset>
                                        @endif
                                    </div>
                                    @if ($quoteDraft)
                                        <div class="crm-quote-result">
                                            <div>
                                                <b>{{ $quoteDraft['caption'] }}</b>
                                                <p class="crm-hint">{{ $quoteDraft['plan'] }} · {{ $quoteDraft['people'] }} {{ $quoteDraft['people'] === 1 ? 'persona' : 'personas' }}. Si cambias los datos, calcula de nuevo.</p>
                                            </div>
                                            <button type="button" class="crm-btn is-primary" wire:click="sendQuote" wire:loading.attr="disabled" wire:target="sendQuote,previewQuote">
                                                <span wire:loading.remove wire:target="sendQuote">Enviar PDF</span>
                                                <span wire:loading wire:target="sendQuote">Enviando…</span>
                                            </button>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if ($mine)
                                <input type="file" class="crm-sr" x-ref="fileInput" accept="{{ \App\Support\CrmInbox\CrmOutgoingFile::ACCEPT }}" x-on:change="fileChosen($event)" tabindex="-1" aria-hidden="true">
                                <div class="crm-drop-hint" x-cloak x-show="dragging" aria-hidden="true">Suelta el archivo para enviárselo a {{ $givenName !== '' ? $givenName : 'el cliente' }}</div>
                                <div class="crm-attach" x-cloak x-show="file.state !== 'idle'" x-bind:class="file.state === 'error' && 'is-error'" role="group" aria-label="Archivo para enviar al cliente" x-on:keydown.escape.stop="cancelFile()">
                                    <div class="crm-attach-row">
                                        <template x-if="file.preview">
                                            <img class="crm-attach-thumb" x-bind:src="file.preview" alt="Vista previa de la imagen">
                                        </template>
                                        <span class="crm-media-ext" x-show="!file.preview" x-text="fileExt()"></span>
                                        <span class="crm-attach-name">
                                            <b x-text="file.name"></b>
                                            <small class="crm-hint" x-text="fileStatus()"></small>
                                        </span>
                                        <button type="button" class="crm-icon-btn is-sm" x-on:click="cancelFile()" x-bind:disabled="file.state === 'sending'" aria-label="Quitar el archivo" title="Quitar el archivo (Esc)">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                        </button>
                                    </div>
                                    <div class="crm-attach-bar" x-show="file.state === 'uploading'" role="progressbar" aria-label="Subiendo el archivo" x-bind:aria-valuenow="file.progress" aria-valuemin="0" aria-valuemax="100"><span x-bind:style="'width:' + file.progress + '%'"></span></div>
                                    <p class="crm-attach-error" x-show="file.state === 'error'" role="alert">
                                        <span x-text="file.error"></span>
                                        <button type="button" class="crm-btn" x-on:click="resetFile(); pickFile()">Elegir otro archivo</button>
                                    </p>
                                    <div class="crm-attach-send" x-show="file.state === 'ready' || file.state === 'sending'">
                                        <input type="text" x-ref="fileCaption" x-model="file.caption" maxlength="1024" placeholder="Mensaje que acompaña al archivo (opcional)" aria-label="Mensaje que acompaña al archivo" x-bind:disabled="file.state === 'sending'" x-on:keydown.enter.prevent="sendFile()">
                                        <button type="button" class="crm-btn is-primary" x-on:click="sendFile()" x-bind:disabled="file.state !== 'ready'">
                                            <span x-show="file.state === 'ready'">Enviar al cliente</span>
                                            <span x-cloak x-show="file.state === 'sending'">Enviando…</span>
                                        </button>
                                    </div>
                                    <p class="crm-hint crm-attach-help" x-show="file.state === 'ready'">El cliente lo recibe por WhatsApp desde la línea por la que escribió. Queda en el hilo y en la auditoría.</p>
                                </div>
                            @endif

                            <div class="crm-compose" x-data="{ mode: 'reply' }" x-bind:class="mode === 'note' && 'is-note'">
                                <div class="crm-compose-tabs" role="tablist" aria-label="Tipo de mensaje">
                                    <button type="button" role="tab" class="crm-ctab" x-on:click="mode = 'reply'; $nextTick(() => $refs.draft?.focus())" x-bind:aria-selected="mode === 'reply'" aria-selected="true">Responder</button>
                                    <button type="button" role="tab" class="crm-ctab is-note" x-on:click="mode = 'note'; $nextTick(() => $refs.draft?.focus())" x-bind:aria-selected="mode === 'note'" aria-selected="false" title="Queda en el hilo. No sale a WhatsApp.">Nota interna</button>
                                    @if ($quickReplies !== [])
                                        <span class="crm-ctab-hint">Escribe <span class="crm-kbd">/</span> para respuestas guardadas</span>
                                    @endif
                                </div>
                                @if ($quickReplies !== [])
                                    <div class="crm-qchips">
                                        @foreach (array_slice($quickReplies, 0, 5) as $reply)
                                            <button type="button" class="crm-qchip" wire:key="qchip-{{ $case['handoff_id'] }}-{{ $loop->index }}" x-on:click="pick(@js($reply))" title="{{ \Illuminate\Support\Str::limit($reply['text'], 140) }}">{{ $reply['label'] }}</button>
                                        @endforeach
                                    </div>
                                @endif
                                <div class="crm-qr-pop" x-cloak x-show="qr.open" x-on:click.outside="closeReplies()" role="listbox" aria-label="Respuestas rápidas">
                                    <template x-for="(reply, index) in matches()" x-bind:key="(reply.id || 'cfg') + '-' + index">
                                        <button type="button" class="crm-qr-item" role="option" x-bind:aria-selected="index === qr.index" x-on:mouseenter="qr.index = index" x-on:click="pick(reply)">
                                            <b x-text="reply.label"></b>
                                            <span x-text="reply.text"></span>
                                        </button>
                                    </template>
                                    <p class="crm-qr-none" x-show="matches().length === 0">Ninguna respuesta coincide.</p>
                                    <p class="crm-qr-help"><span class="crm-kbd">↑</span><span class="crm-kbd">↓</span> elegir · <span class="crm-kbd">Enter</span> insertar · <span class="crm-kbd">Esc</span> cerrar</p>
                                </div>
                                @if ($documents !== [])
                                    <div class="crm-doc-pop" x-cloak x-show="docs.open" x-on:click.outside="docs.open = false" x-on:keydown.escape.stop="docs.open = false" role="menu" aria-label="Documentos aprobados">
                                        @foreach ($documents as $document)
                                            <button type="button" class="crm-doc-item" role="menuitem" wire:key="doc-{{ $document['id'] }}" x-on:click="sendDocument({{ $document['id'] }})">
                                                <b>{{ $document['title'] }}</b>
                                                <span>{{ $document['description'] !== '' ? $document['description'] : 'PDF · '.number_format(max(1, intdiv($document['size'], 1024)), 0, ',', '.').' KB' }} · se envía al hacer clic</span>
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                                <label class="crm-sr" for="crm-draft-{{ $case['handoff_id'] }}">Respuesta</label>
                                <textarea
                                    id="crm-draft-{{ $case['handoff_id'] }}"
                                    x-ref="draft"
                                    wire:ignore
                                    rows="1"
                                    maxlength="2000"
                                    placeholder="{{ $givenName !== '' ? 'Escribe tu respuesta a '.$givenName.'…' : 'Escribe tu respuesta…' }}"
                                    x-bind:placeholder="mode === 'note' ? 'Nota para el equipo: el cliente no la ve' : @js($givenName !== '' ? 'Escribe tu respuesta a '.$givenName.'…' : 'Escribe tu respuesta…')"
                                    x-on:input="chars = $refs.draft.value.length; remember(); grow(); watchSlash()"
                                    x-on:keydown="repliesKey($event)"
                                    x-on:keydown.enter="if (!$event.defaultPrevented && !$event.shiftKey) { $event.preventDefault(); mode === 'note' ? note() : submit() }"
                                    x-on:keydown.escape="if (!$event.defaultPrevented) $el.blur()"
                                    @if ($mine) x-on:paste="mode === 'reply' && pasteFile($event)" @endif
                                ></textarea>
                                <div class="crm-compose-bar">
                                    @include('filament.crm.partials.emoji-picker', ['scope' => '.crm-compose', 'target' => 'textarea', 'triggerClass' => 'crm-tool is-icon', 'toggleEvent' => 'crm-emoji'])
                                    @if ($mine)
                                        <button type="button" class="crm-tool is-icon" x-on:click="pickFile()" x-bind:disabled="file.state === 'uploading' || file.state === 'sending'" title="Adjuntar un archivo de tu computadora: PDF, imagen, Word o Excel, hasta {{ \App\Support\CrmInbox\CrmOutgoingFile::maxLabel() }} (A). También puedes arrastrarlo o pegarlo." aria-label="Adjuntar un archivo para el cliente">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.4 11.1l-9.2 9.2a6 6 0 01-8.5-8.5l9.2-9.2a4 4 0 015.7 5.7l-9.2 9.2a2 2 0 01-2.8-2.8l8.5-8.5"/></svg>
                                        </button>
                                    @endif
                                    @if ($documents !== [])
                                        <button type="button" class="crm-tool is-icon" x-on:click="docs.open = !docs.open" x-bind:aria-expanded="docs.open" x-bind:disabled="docs.sending" title="Enviar un documento aprobado de la Biblioteca (D)" aria-label="Enviar un documento aprobado">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 016.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 014 19.5v-15A2.5 2.5 0 016.5 2z"/><path d="M9 7h7"/></svg>
                                        </button>
                                    @endif
                                    @if (! $quoteOpen)
                                        <button type="button" class="crm-tool is-icon" wire:click="openQuote" wire:loading.attr="disabled" wire:target="openQuote" title="Cotizar y enviar el PDF (Q)" aria-label="Enviar propuesta">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/><path d="M9 15h6"/></svg>
                                        </button>
                                    @endif
                                    @if ($quickReplies !== [])
                                        <button type="button" class="crm-tool is-icon" x-on:click="qr.open ? closeReplies() : openReplies(false)" x-bind:aria-expanded="qr.open" title="Respuestas guardadas (/)" aria-label="Respuestas guardadas">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2L4.5 13.5H12L11 22l8.5-11.5H12z"/></svg>
                                        </button>
                                    @endif
                                    @if ($mine && ($copilot['draft'] ?? null))
                                        <button type="button" class="crm-tool crm-draft-btn" x-ref="draftBtn" x-on:click="insert(@js($copilot['draft']))" title="{{ $copilot['draft'] }}">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M2.5 13.5l1-3.5 7-7 2.5 2.5-7 7zM9.5 4l2.5 2.5"/></svg>
                                            Borrador <span class="crm-kbd" aria-hidden="true">B</span>
                                        </button>
                                    @endif
                                    <span class="crm-compose-hint">Enter envía · Shift + Enter nueva línea</span>
                                    <span x-cloak x-show="chars >= 1600" class="crm-compose-hint crm-num" x-text="chars + ' / 2000'"></span>
                                    <button type="button" class="crm-send" x-on:click="mode === 'note' ? note() : submit()" x-bind:disabled="sending || chars === 0" x-bind:title="mode === 'note' ? 'Guardar la nota en el hilo' : 'Enviar por WhatsApp'">
                                        <span x-text="mode === 'note' ? 'Guardar nota' : 'Enviar'">Enviar</span>
                                        <svg x-show="!sending" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4z"/></svg>
                                        <span x-cloak x-show="sending" class="crm-spin" aria-hidden="true"></span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endif
                @endif
            </section>

            <aside class="crm-pane crm-side" x-bind:class="sideOpen ? '' : 'is-collapsed'" aria-label="Cliente">
                @if ($case === null)
                    <div class="crm-side-head">
                        <p class="crm-kicker">Cliente</p>
                        <button type="button" class="crm-icon-btn" x-on:click="toggleSide()" x-bind:aria-expanded="sideOpen" x-bind:aria-label="sideOpen ? 'Plegar el panel' : 'Abrir el panel'">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 3l5 5-5 5"/></svg>
                        </button>
                    </div>
                    <div class="crm-side-body">
                        <p class="crm-empty">Elige un caso y aquí ves quién es, qué busca y qué falta para cotizar.</p>
                    </div>
                @else
                    @php
                        $client = $copilot['client'] ?? ['since' => null, 'conversations' => 0];
                        $conversations = (int) ($client['conversations'] ?? 0);
                        $ready = (int) ($copilot['ready'] ?? 0);
                    @endphp
                    <div class="crm-side-head crm-id">
                        <span class="crm-av is-quiet is-lg" aria-hidden="true">{{ $mark($case['name']) }}</span>
                        <div class="crm-id-text">
                            <b class="crm-id-name">{{ $case['name'] }}</b>
                            <span class="crm-id-phone" x-data="{ copied: false }">
                                <span class="crm-num" @if ($case['lid'] ?? false) title="Identificador {{ $case['phone'] }}: no es un número de teléfono" @endif>{{ $case['phone_label'] }}</span>
                                @unless ($case['lid'] ?? false)
                                <button
                                    type="button"
                                    class="crm-copy"
                                    x-on:click="navigator.clipboard?.writeText(@js($case['phone_label'])).then(() => { copied = true; setTimeout(() => copied = false, 1500) }).catch(() => {})"
                                    x-bind:title="copied ? 'Copiado' : 'Copiar teléfono'"
                                    aria-label="Copiar teléfono"
                                >
                                    <svg x-show="!copied" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="5" y="5" width="8" height="8" rx="1.5"/><path d="M3 10V4a1 1 0 011-1h6"/></svg>
                                    <svg x-cloak x-show="copied" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 8.5l3 3 7-7"/></svg>
                                </button>
                                @endunless
                            </span>
                            <span class="crm-id-meta">
                                {{ $client['since'] ? 'Cliente desde '.$client['since'] : 'Llegó por WhatsApp' }}@if ($conversations > 1) · {{ $conversations }}.ª conversación @endif
                            </span>
                        </div>
                        <button type="button" class="crm-icon-btn" x-on:click="toggleSide()" x-bind:aria-expanded="sideOpen" x-bind:aria-label="sideOpen ? 'Plegar el panel' : 'Abrir el panel'">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 3l5 5-5 5"/></svg>
                        </button>
                    </div>
                    <div class="crm-side-body">
                        <section class="crm-section">
                            <h3 class="crm-sr">Ficha en IntegraCorp</h3>
                            @if ($directory === null)
                                <div class="crm-skeleton" wire:key="directory-{{ $case['handoff_id'] }}" x-init="$wire.loadDirectory()" aria-label="Buscando la ficha">
                                    <i style="width: 70%"></i>
                                    <i style="width: 45%"></i>
                                </div>
                            @elseif ($directory['status'] === 'none')
                                <div class="crm-ficha">
                                    <span class="crm-ficha-ico" aria-hidden="true">?</span>
                                    <div>
                                        <b>Sin ficha en IntegraCorp</b>
                                        @if (isset($directory['document']))
                                            <span>Ni este número ni la cédula <span class="crm-num">{{ number_format((int) $directory['document'], 0, ',', '.') }}</span> están en afiliados ni agentes.</span>
                                        @else
                                            <span>Se busca sola cuando el cliente escriba su cédula.</span>
                                        @endif
                                    </div>
                                </div>
                            @else
                                <div class="crm-ficha is-match">
                                    <span class="crm-ficha-ico" aria-hidden="true">✓</span>
                                    <div>
                                        <b>{{ $directory['kind_label'] }} · {{ $directory['name'] }}</b>
                                        <span>
                                            {{ ($directory['via'] ?? null) === 'document' ? 'Encontrada por cédula' : 'Encontrada por el teléfono' }}
                                            @if ($directory['url'])
                                                · <a class="crm-link" href="{{ $directory['url'] }}" target="_blank" rel="noopener noreferrer">Abrir ficha</a>
                                            @endif
                                        </span>
                                    </div>
                                </div>
                                @if ($client360 !== [])
                                    <dl class="crm-360">
                                        @foreach ($client360 as $line)
                                            <dt>{{ $line['label'] }}</dt>
                                            <dd class="{{ isset($line['tone']) ? 'is-'.$line['tone'] : '' }}" wire:key="c360-{{ $case['handoff_id'] }}-{{ $loop->index }}">{{ $line['value'] }}</dd>
                                        @endforeach
                                    </dl>
                                @endif
                            @endif
                        </section>

                        @if ($operationsCases !== null)
                            <section class="crm-section" aria-label="Casos abiertos del cliente en Operaciones">
                                <div class="crm-ops-head">
                                    <h3 class="crm-h">Casos en Operaciones</h3>
                                    @if ($operationsCases['total'] > 0)
                                        <span class="crm-ops-sum">
                                            @if ($operationsCases['pending'] > 0)
                                                <span class="crm-ops-chip is-warn crm-num">{{ $operationsCases['pending'] }} {{ $operationsCases['pending'] === 1 ? 'pendiente' : 'pendientes' }}</span>
                                            @endif
                                            @if ($operationsCases['managing'] > 0)
                                                <span class="crm-ops-chip is-info crm-num">{{ $operationsCases['managing'] }} en gestión</span>
                                            @endif
                                        </span>
                                    @endif
                                </div>
                                @if ($operationsCases['total'] === 0)
                                    <p class="crm-ops-more" style="margin:0;">Sin casos abiertos en Operaciones para este teléfono o cédula.</p>
                                @else
                                    @foreach ($operationsCases['groups'] as $group)
                                        <div class="crm-ops-group" wire:key="ops-{{ $case['handoff_id'] }}-{{ $group['key'] }}">
                                            <b>{{ $group['label'] }} · <span class="crm-num">{{ $group['total'] }}</span></b>
                                            <ul class="crm-ops-list">
                                                @foreach ($group['items'] as $item)
                                                    <li wire:key="ops-{{ $case['handoff_id'] }}-{{ $item['key'] }}">
                                                        @if ($item['url'])
                                                            <a class="crm-ops-item {{ $item['tone'] === 'warn' ? 'is-warn' : '' }}" href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer" title="Abrir en Operaciones (pestaña nueva)">
                                                        @else
                                                            <div class="crm-ops-item {{ $item['tone'] === 'warn' ? 'is-warn' : '' }}">
                                                        @endif
                                                            <span class="crm-ops-top"><strong>{{ $item['code'] }}{{ $item['url'] ? ' ↗' : '' }}</strong><span class="crm-ops-st">{{ $item['status'] }}</span></span>
                                                            @if ($item['title'] !== '')
                                                                <span>{{ $item['title'] }}</span>
                                                            @endif
                                                            <span class="crm-ops-meta">{{ implode(' · ', array_filter([$item['since'], $item['owner'] ? 'Atiende: '.$item['owner'] : null])) }}</span>
                                                        @if ($item['url'])
                                                            </a>
                                                        @else
                                                            </div>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                            @if ($group['total'] > count($group['items']))
                                                <span class="crm-ops-more">Y {{ $group['total'] - count($group['items']) }} más en Operaciones.</span>
                                            @endif
                                        </div>
                                    @endforeach
                                    @unless ($operationsCases['can_open'])
                                        <p class="crm-ops-more" style="margin:0;">No tienes acceso al panel de Operaciones para abrirlos.</p>
                                    @endunless
                                @endif
                            </section>
                        @endif

                        @if ($copilot !== null)
                            <section class="crm-section">
                                <h3 class="crm-h"><span class="crm-sol-k">SolIA</span>· Lo que dijo el cliente</h3>
                                @if ($copilot['handoff'] !== [] || $copilot['need'] || $copilot['summary'] || $copilot['notes'])
                                    @if ($copilot['need'])
                                        <p class="crm-need">{{ $copilot['need'] }}</p>
                                    @endif
                                    @if ($copilot['handoff'] !== [])
                                        <dl class="crm-handoff-summary">
                                            @foreach ($copilot['handoff'] as $block)
                                                <div class="crm-handoff-block is-{{ $block['key'] }}" wire:key="handoff-{{ $case['handoff_id'] }}-{{ $block['key'] }}">
                                                    <dt>{{ $block['label'] }}</dt>
                                                    <dd>{{ $block['value'] }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    @elseif ($copilot['summary'])
                                        <p class="crm-copilot-summary">{{ $copilot['summary'] }}</p>
                                    @endif
                                    @if ($copilot['notes'])
                                        <p class="crm-copilot-note"><span>Notas</span> {{ $copilot['notes'] }}</p>
                                    @endif
                                @else
                                    <p class="crm-hint">SolIA no dejó resumen de este caso.</p>
                                @endif
                            </section>

                            <section class="crm-section">
                                <h3 class="crm-h">
                                    Datos para cotizar
                                    <span class="crm-prog" role="progressbar" aria-valuemin="0" aria-valuemax="4" aria-valuenow="{{ $ready }}" aria-label="Datos listos"><i style="width: {{ $ready * 25 }}%"></i></span>
                                    <span class="crm-prog-n crm-num">{{ $ready }} de 4</span>
                                </h3>
                                <dl class="crm-facts">
                                    @foreach ($copilot['facts'] as $fact)
                                        <dt>{{ $fact['label'] }}</dt>
                                        <dd wire:key="fact-{{ $case['handoff_id'] }}-{{ $fact['key'] }}">
                                            <span class="crm-fact-value">{{ $fact['value'] }}</span>
                                            @if ($fact['anchor'])
                                                <button type="button" class="crm-src" x-on:click="jump(@js($fact['anchor']))" title="Ir al mensaje del que salió">{{ $fact['source'] }} ↗</button>
                                            @else
                                                <span class="crm-src is-static">{{ $fact['source'] }}</span>
                                            @endif
                                        </dd>
                                    @endforeach
                                    @foreach ($copilot['missing'] as $gap)
                                        <dt>{{ $gap['label'] }}</dt>
                                        <dd class="is-missing" wire:key="gap-{{ $case['handoff_id'] }}-{{ $gap['key'] }}">
                                            <span>Falta</span>
                                            @if ($mine && isset($copilot['asks'][$gap['key']]))
                                                <button type="button" class="crm-ask" x-on:click="$dispatch('crm-insert', { text: @js($copilot['asks'][$gap['key']]) })" title="{{ $copilot['asks'][$gap['key']] }}">Pedirlo</button>
                                            @endif
                                        </dd>
                                    @endforeach
                                </dl>
                                @if ($mine && $copilot['quote'] && ! $quoteOpen)
                                    <button type="button" class="crm-btn is-primary is-block" wire:click="prefillQuote" wire:loading.attr="disabled" wire:target="prefillQuote,useSuggestion">Cotizar con estos datos</button>
                                @elseif (! $mine && $copilot['facts'] !== [])
                                    <p class="crm-hint">Toma el caso para cotizar con estos datos.</p>
                                @endif
                            </section>
                        @endif

                        @if ($copilot !== null && ($copilot['enroll'] ?? []) !== [])
                            @php
                                $enrollReady = count(array_filter($copilot['enroll'], fn (array $item): bool => $item['value'] !== null));
                            @endphp
                            <section class="crm-section">
                                <h3 class="crm-h">
                                    Para afiliar
                                    <span class="crm-prog" role="progressbar" aria-valuemin="0" aria-valuemax="3" aria-valuenow="{{ $enrollReady }}" aria-label="Datos para afiliar"><i style="width: {{ round($enrollReady / 3 * 100) }}%"></i></span>
                                    <span class="crm-prog-n crm-num">{{ $enrollReady }} de 3</span>
                                </h3>
                                <dl class="crm-facts">
                                    @foreach ($copilot['enroll'] as $item)
                                        <dt>{{ $item['label'] }}</dt>
                                        @if ($item['value'] !== null)
                                            <dd wire:key="enroll-{{ $case['handoff_id'] }}-{{ $item['key'] }}">
                                                <span class="crm-fact-value">{{ $item['value'] }}</span>
                                                @if ($item['anchor'])
                                                    <button type="button" class="crm-src" x-on:click="jump(@js($item['anchor']))" title="Ir al mensaje del que salió">{{ $item['source'] }} ↗</button>
                                                @endif
                                            </dd>
                                        @else
                                            <dd class="is-missing" wire:key="enroll-gap-{{ $case['handoff_id'] }}-{{ $item['key'] }}">
                                                <span>Falta</span>
                                                @if ($mine && isset($copilot['asks'][$item['key']]))
                                                    <button type="button" class="crm-ask" x-on:click="$dispatch('crm-insert', { text: @js($copilot['asks'][$item['key']]) })" title="{{ $copilot['asks'][$item['key']] }}">Pedirlo</button>
                                                @endif
                                            </dd>
                                        @endif
                                    @endforeach
                                </dl>
                            </section>
                        @endif

                        @if (($history ?? []) !== [])
                            <section class="crm-section">
                                <h3 class="crm-h">Conversaciones anteriores <span class="crm-prog-n crm-num">{{ count($history) }}</span></h3>
                                <ul class="crm-history">
                                    @foreach ($history as $past)
                                        <li wire:key="past-{{ $past['handoff_id'] }}">
                                            <span class="crm-history-top"><span class="crm-num">{{ $past['date'] }} · {{ $past['area'] }}</span><span>{{ $past['open'] ? 'Abierta' : ($past['by'] ? (($past['finished'] ?? false) ? 'Finalizó '.$past['by'] : 'Atendió '.$past['by']) : 'Sin tomar') }}</span></span>
                                            @if ($past['outcome'])
                                                <span class="crm-history-out">{{ $past['outcome'] }}@if ($past['note']) · <span class="crm-hint">{{ $past['note'] }}</span>@endif</span>
                                            @endif
                                            @if ($past['motivo'] !== '')
                                                <span class="crm-hint">{{ $past['motivo'] }}</span>
                                            @endif
                                            @if (isset($historyThreads[$past['handoff_id']]))
                                                <div class="crm-history-thread">
                                                    @forelse ($historyThreads[$past['handoff_id']] as $line)
                                                        <p><b>{{ $line['author'] }} · {{ $line['time'] }}</b><br>{{ $line['text'] }}</p>
                                                    @empty
                                                        <p class="crm-hint">No hay mensajes guardados de esa conversación.</p>
                                                    @endforelse
                                                </div>
                                            @else
                                                <button type="button" class="crm-link" wire:click="openHistory('{{ $past['handoff_id'] }}')" wire:loading.attr="disabled" wire:target="openHistory">Ver la conversación</button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endif

                        @if (($copilot['proposals'] ?? []) !== [])
                            <section class="crm-section">
                                <h3 class="crm-h">Propuestas</h3>
                                <ul class="crm-props">
                                    @foreach ($copilot['proposals'] as $proposal)
                                        <li class="{{ $loop->last ? 'is-current' : '' }}" wire:key="prop-{{ $case['handoff_id'] }}-{{ $loop->index }}">
                                            <span class="crm-who {{ $proposal['mine'] ? 'is-team' : 'is-sol' }}">{{ $proposal['by'] }}</span>
                                            <span class="crm-prop-text"><span class="crm-num">{{ $proposal['control'] }}</span>@if ($proposal['detail'] !== '') · {{ $proposal['detail'] }}@endif</span>
                                            <b class="crm-num">{{ $proposal['total'] }}</b>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endif

                        @if ($case['timeline'] !== [])
                            <section class="crm-section" x-data="{ open: false }">
                                <button type="button" class="crm-acc" x-on:click="open = !open" x-bind:aria-expanded="open" aria-controls="crm-tl-{{ $case['handoff_id'] }}">
                                    Recorrido <span>{{ count($case['timeline']) }} {{ count($case['timeline']) === 1 ? 'evento' : 'eventos' }}</span>
                                    <svg x-bind:class="open && 'is-open'" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 3l5 5-5 5"/></svg>
                                </button>
                                <ol class="crm-timeline" id="crm-tl-{{ $case['handoff_id'] }}" x-cloak x-show="open" x-collapse>
                                    @foreach ($case['timeline'] as $event)
                                        <li><span class="crm-timeline-label">{{ $event['label'] }}</span><time>{{ $event['time'] }}</time></li>
                                    @endforeach
                                </ol>
                            </section>
                        @endif
                    </div>
                @endif
            </aside>
        </div>

        <div class="crm-scrim" wire:ignore x-cloak x-show="confirm.open" x-transition.opacity x-on:keydown.escape.window="confirm.open = false" x-on:click.self="confirm.open = false">
            <div class="crm-dialog" role="alertdialog" aria-modal="true" aria-labelledby="crm-confirm-title" aria-describedby="crm-confirm-body" x-trap.noscroll="confirm.open">
                <div class="crm-dialog-icon" x-bind:class="confirm.danger && 'is-danger'" aria-hidden="true">
                    <svg viewBox="0 0 16 16" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M8 5v4M8 11.5v.01M2 13.5L8 2.5l6 11H2z"/></svg>
                </div>
                <h3 id="crm-confirm-title" x-text="confirm.title"></h3>
                <p id="crm-confirm-body" x-text="confirm.body"></p>
                <div class="crm-outcome" x-show="confirm.reason">
                    <label for="crm-force-reason"><b>Razón (obligatoria)</b></label>
                    <textarea id="crm-force-reason" rows="3" maxlength="{{ $forceReasonMax }}" x-model="confirm.reasonText" placeholder="Ej.: WhatsApp quedó desvinculado y la conversación no se puede devolver ni finalizar." aria-describedby="crm-force-reason-count"></textarea>
                    <small id="crm-force-reason-count" class="crm-hint" x-text="(confirm.reasonText || '').trim().length < {{ $forceReasonMin }} ? 'Mínimo {{ $forceReasonMin }} caracteres (' + (confirm.reasonText || '').trim().length + ')' : (confirm.reasonText || '').trim().length + ' / {{ $forceReasonMax }}'"></small>
                </div>
                <div class="crm-outcome" x-show="confirm.outcome">
                    <b>¿Cómo terminó?</b>
                    <div class="crm-outcome-list" role="radiogroup" aria-label="Cómo terminó el caso">
                        @foreach ($outcomes as $value => $label)
                            <button type="button" role="radio" x-bind:aria-pressed="confirm.picked === @js($value)" x-bind:aria-checked="confirm.picked === @js($value)" x-on:click="confirm.picked = @js($value)">{{ $label }}</button>
                        @endforeach
                    </div>
                    <input type="text" maxlength="255" x-model="confirm.note" x-bind:placeholder="confirm.picked === 'otro' ? 'Cuenta en una línea qué pasó (obligatorio)' : 'Nota (opcional)'" aria-label="Nota del cierre" x-on:keydown.enter.prevent="accept()">
                </div>
                <p class="crm-hint" x-show="filing.loading">Revisando si el cliente envió archivos…</p>
                <p class="crm-filing-error" x-show="filing.failed">No se pudo revisar si hay archivos del cliente. <button type="button" class="crm-link" x-on:click="filing.failed = false; loadFiling()">Reintentar</button></p>
                <div class="crm-filing" x-show="filing.files.length > 0">
                    <b x-text="filing.files.length === 1 ? 'El cliente envió 1 archivo' : 'El cliente envió ' + filing.files.length + ' archivos'"></b>
                    <ul class="crm-filing-files">
                        <template x-for="file in filing.files" x-bind:key="file.id">
                            <li><span x-text="file.type_label"></span> · <span x-text="file.name"></span> <small class="crm-hint" x-text="file.size + ' · ' + file.time"></small></li>
                        </template>
                    </ul>
                    <span>¿A qué caso de telemedicina corresponden? <small class="crm-hint">Se agregan a sus documentos.</small></span>
                    <template x-if="filing.choice !== ''">
                        <div class="crm-filing-choice">
                            <span x-text="filing.choiceLabel"></span>
                            <button type="button" class="crm-link" x-on:click="filing.choice = ''; filing.choiceLabel = ''">Cambiar</button>
                        </div>
                    </template>
                    <div x-show="filing.choice === ''" class="crm-filing-pick">
                        <template x-if="filing.suggestions.length > 0">
                            <div class="crm-filing-list" role="listbox" aria-label="Casos sugeridos">
                                <template x-for="option in filing.suggestions" x-bind:key="'s' + option.id">
                                    <button type="button" role="option" x-on:click="pickCase(option)">
                                        <b x-text="option.label"></b><small x-text="option.detail"></small><em x-show="option.hint" x-text="option.hint"></em>
                                    </button>
                                </template>
                            </div>
                        </template>
                        <input type="search" maxlength="80" x-model="filing.term" x-on:input.debounce.350ms="searchCases()" x-on:keydown.enter.prevent placeholder="Buscar por número de caso, paciente o teléfono" aria-label="Buscar caso de telemedicina">
                        <p class="crm-hint" x-show="filing.searching">Buscando…</p>
                        <p class="crm-hint" x-show="!filing.searching && filing.term.trim().length >= 3 && filing.results.length === 0">No hay casos con ese dato.</p>
                        <div class="crm-filing-list" x-show="filing.results.length > 0" role="listbox" aria-label="Resultados de la búsqueda">
                            <template x-for="option in filing.results" x-bind:key="'r' + option.id">
                                <button type="button" role="option" x-on:click="pickCase(option)">
                                    <b x-text="option.label"></b><small x-text="option.detail"></small>
                                </button>
                            </template>
                        </div>
                        <button type="button" class="crm-link" x-on:click="pickCase(null)">No corresponden a ningún caso</button>
                    </div>
                </div>
                <div class="crm-dialog-actions">
                    <button type="button" class="crm-btn" x-on:click="confirm.open = false">Cancelar</button>
                    <button type="button" class="crm-btn" x-bind:class="confirm.danger ? 'is-danger' : 'is-primary'" x-bind:disabled="!canAccept()" x-on:click="accept()" x-text="confirm.label"></button>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
