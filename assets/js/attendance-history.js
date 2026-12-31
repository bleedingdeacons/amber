/**
 * Copying and printing the attendance history on the Reports screen.
 *
 * Everything is read back from the tables on the page, so what is copied is what is shown.
 */
(function () {
    'use strict';

    const report = document.querySelector('.ah-report');
    if (!report) {
        return;
    }

    const MARKS = { attended: '✓', proxy: 'P', absent: '' };
    const WORDS = { attended: 'Yes', proxy: 'Proxy', absent: 'No' };
    const text = (element) => element.textContent.trim().replace(/\s+/g, ' ');
    const colour = (name) => getComputedStyle(report).getPropertyValue('--ah-' + name).trim();

    function read(section) {
        const table = section.querySelector('table');

        return {
            title: section.dataset.title + ': ' + text(report.querySelector('.ah-title')),
            summary: text(section.querySelector('.ah-summary')),
            one: text(table.querySelector('.ah-dates > :first-child')),
            dates: Array.from(table.querySelectorAll('.ah-dates span'), text),
            turnout: Array.from(table.querySelectorAll('.ah-count'), text),
            rows: Array.from(table.tBodies[0].rows, (row) => ({
                name: text(row.cells[0]),
                presence: Array.from(row.querySelectorAll('.ah-cell'), (cell) => cell.dataset.presence),
                attended: text(row.querySelector('.ah-total')),
                rate: text(row.querySelector('.ah-percent')),
            })),
        };
    }

    // A spreadsheet runs a cell that starts like a formula, whatever it is pasted from.
    function plain(name) {
        return /^\s*[=+\-@]/.test(name) ? "'" + name : name;
    }

    // -- As a table -------------------------------------------------------

    function asText(grid) {
        return [
            [grid.one, ...grid.dates, 'Attended', 'Rate'],
            ...grid.rows.map((row) => [
                plain(row.name), ...row.presence.map((presence) => WORDS[presence]), row.attended, row.rate,
            ]),
            ['Number attending', ...grid.turnout, '', ''],
        ].map((cells) => cells.join('\t')).join('\n');
    }

    // Styled on every cell, as that is all that Word, Outlook and Gmail keep.
    function asTable(grid) {
        const table = document.createElement('table');
        table.style.cssText = 'border-collapse:collapse;font-family:Arial,sans-serif;font-size:10pt';

        const add = (row, content, style) => {
            const cell = row.insertCell();
            cell.textContent = content;
            cell.style.cssText = 'border:1px solid ' + colour('line') + ';padding:2px 5px;' + style;
        };
        const centred = 'text-align:center;';
        const bold = 'font-weight:bold;';
        const fills = {
            attended: 'background:' + colour('attended') + ';color:#ffffff;',
            proxy: 'background:' + colour('proxy') + ';',
            absent: '',
        };

        const headings = table.insertRow();
        add(headings, grid.one, bold);
        grid.dates.forEach((date) => add(headings, date, bold + centred));
        add(headings, 'Attended', bold + centred);
        add(headings, 'Rate', bold + centred);

        grid.rows.forEach((row) => {
            const line = table.insertRow();
            add(line, plain(row.name), '');
            row.presence.forEach((presence) => add(line, MARKS[presence], centred + fills[presence]));
            add(line, row.attended, centred);
            add(line, row.rate, centred);
        });

        const totals = table.insertRow();
        add(totals, 'Number attending', bold);
        grid.turnout.forEach((count) => add(totals, count, bold + centred));
        add(totals, '', '');
        add(totals, '', '');

        return table;
    }

    async function copyTable(grid) {
        const table = asTable(grid);

        if (window.ClipboardItem && navigator.clipboard) {
            await navigator.clipboard.write([new ClipboardItem({
                'text/html': new Blob([table.outerHTML], { type: 'text/html' }),
                'text/plain': new Blob([asText(grid)], { type: 'text/plain' }),
            })]);
            return 'Table copied.';
        }

        // Browsers keep the clipboard from a site without https, but still copy a selection.
        document.body.append(table);
        const range = document.createRange();
        range.selectNode(table);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        const copied = document.execCommand('copy');
        selection.removeAllRanges();
        table.remove();
        if (!copied) {
            throw new Error('The browser refused to copy.');
        }
        return 'Table copied.';
    }

    // -- As a picture -----------------------------------------------------

    function draw(grid) {
        const MARGIN = 20;
        const TOP = 66;
        const BARS = 60;
        const DATES = 62;
        const ROW = 24;
        const COLUMN = 28;
        const TOTALS = 200;
        const BAR = 40;
        const font = (size, weight) => (weight || 400) + ' ' + size + 'px "Segoe UI", Arial, sans-serif';

        const canvas = document.createElement('canvas');
        const pen = canvas.getContext('2d');

        pen.font = font(13);
        const names = 16 + Math.ceil(Math.max(
            pen.measureText('Number attending').width,
            ...grid.rows.map((row) => pen.measureText(row.name).width)
        ));
        pen.font = font(16, 600);
        const heading = pen.measureText(grid.title).width;
        const width = 2 * MARGIN + Math.ceil(Math.max(names + grid.dates.length * COLUMN + TOTALS, heading));
        const height = TOP + BARS + DATES + grid.rows.length * ROW + MARGIN;

        // Twice the size, to stay sharp when it is pasted into a page and printed.
        canvas.width = width * 2;
        canvas.height = height * 2;
        pen.scale(2, 2);

        const ink = colour('ink');
        const write = (content, x, y, size, options) => {
            pen.font = font(size, options && options.weight);
            pen.fillStyle = (options && options.colour) || ink;
            pen.textAlign = (options && options.align) || 'left';
            pen.fillText(content, x, y);
        };
        const box = (x, y, w, h, fill, radii) => {
            pen.fillStyle = fill;
            pen.beginPath();
            pen.roundRect(x, y, w, h, radii);
            pen.fill();
        };

        pen.fillStyle = '#ffffff';
        pen.fillRect(0, 0, width, height);
        pen.textBaseline = 'middle';

        write(grid.title, MARGIN, MARGIN + 8, 16, { weight: 600 });
        write(grid.summary, MARGIN, MARGIN + 30, 13, { colour: colour('muted') });

        const left = MARGIN + names;
        const right = left + grid.dates.length * COLUMN;
        const baseline = TOP + BARS;
        const most = Math.max(1, ...grid.turnout.map(Number));

        write('Number attending', MARGIN, baseline - 8, 13);
        grid.turnout.forEach((count, index) => {
            const x = left + index * COLUMN;
            const tall = Number(count) / most * BAR;
            box(x + 6, baseline - tall, 16, tall, colour('attended'), [3, 3, 0, 0]);
            write(count, x + COLUMN / 2, baseline - tall - 8, 11, { align: 'center' });
        });
        pen.fillStyle = colour('line');
        pen.fillRect(MARGIN, baseline, right + TOTALS - MARGIN, 1);

        const first = baseline + DATES;
        write(grid.one, MARGIN, first - 10, 13, { weight: 600 });
        grid.dates.forEach((date, index) => {
            pen.save();
            pen.translate(left + index * COLUMN + COLUMN / 2, first - 4);
            pen.rotate(-Math.PI / 2);
            write(date, 0, 0, 11);
            pen.restore();
        });
        write('Attended', right + 60, first - 10, 13, { weight: 600, align: 'right' });
        write('Rate', right + 112, first - 10, 13, { weight: 600, align: 'right' });

        grid.rows.forEach((row, index) => {
            const y = first + index * ROW;
            const middle = y + ROW / 2;
            write(row.name, MARGIN, middle, 13);
            row.presence.forEach((presence, column) => {
                const x = left + column * COLUMN;
                box(x + 2, y + 2, COLUMN - 4, ROW - 4, colour(presence), 3);
                write(MARKS[presence], x + COLUMN / 2, middle, 12, {
                    weight: 600, align: 'center', colour: presence === 'attended' ? '#ffffff' : ink,
                });
            });
            write(row.attended, right + 60, middle, 13, { align: 'right' });
            write(row.rate, right + 112, middle, 13, { align: 'right' });
            box(right + 120, middle - 4, 80, 8, colour('absent'), 3);
            box(right + 120, middle - 4, 80 * parseInt(row.rate, 10) / 100, 8, colour('attended'), 3);
        });

        return new Promise((resolve, reject) => {
            canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('The picture is too big.'))), 'image/png');
        });
    }

    async function copyPicture(grid) {
        const picture = draw(grid);

        if (window.ClipboardItem && navigator.clipboard) {
            // Handed over unfinished, because Safari forgets the click while it waits.
            await navigator.clipboard.write([new ClipboardItem({ 'image/png': picture })]);
            return 'Picture copied.';
        }

        const link = document.createElement('a');
        link.href = URL.createObjectURL(await picture);
        link.download = report.dataset.fileName + '.png';
        link.click();
        URL.revokeObjectURL(link.href);
        return 'This browser cannot copy pictures here, so it was saved as a file.';
    }

    // -- The buttons ------------------------------------------------------

    report.querySelectorAll('.ah-section').forEach((section) => {
        if (!section.querySelector('table')) {
            return;
        }

        const status = section.querySelector('[role=status]');
        section.querySelector('.ah-copy').hidden = false;
        section.querySelectorAll('[data-copy]').forEach((button) => {
            button.addEventListener('click', async () => {
                status.textContent = '';
                try {
                    const copy = button.dataset.copy === 'table' ? copyTable : copyPicture;
                    status.textContent = await copy(read(section));
                } catch (error) {
                    status.textContent = 'It could not be copied. ' + error.message;
                }
            });
        });
    });

    // Browsers suggest the page's title as the name of the PDF.
    const title = document.title;
    window.addEventListener('beforeprint', () => { document.title = report.dataset.fileName; });
    window.addEventListener('afterprint', () => { document.title = title; });

    const print = report.querySelector('.ah-print');
    print.hidden = false;
    print.addEventListener('click', () => window.print());
})();
