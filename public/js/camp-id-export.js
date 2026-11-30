/*
 * Builds every Camp ID as a ZIP: a folder per Circuit, a PDF per Local Church, fronts and backs
 * alternating for double-sided printing. Sizes match resources/views/campids/styles.blade.php.
 */
(() => {
    const button = document.getElementById('camp_id_export');
    const status = document.getElementById('camp_id_export_status');
    if (! button) {
        return;
    }

    const PT = 72 / 25.4;
    const PX = 600 / 25.4;
    const CARD = { width: 105, height: 148.5 };
    const NAME = { left: 12, centre: 96, width: 81, height: 18, size: 17, weight: 700, family: 'Cinzel', colour: '#3b1650', spacing: 0 };
    const CIRCUIT = { left: 16, centre: 107.1, width: 73, height: 5, size: 3.8, weight: 800, family: "'Public Sans'", spacing: -.02 };
    const QR_BOX = { left: 5.1, top: 14.8, width: 29.7, height: 26.4 };
    const QR = { left: 9.95, top: 16.2, size: 20 };
    const QR_NAME = { left: 6.1, centre: 38.8, width: 27.7, height: 3.6, size: 2.9, weight: 800, family: "'Public Sans'", colour: '#3b1650', spacing: 0 };
    const FONTS = 'https://fonts.googleapis.com/css2?family=Cinzel:wght@700&family=Public+Sans:wght@800&display=block';

    const encoder = new TextEncoder();
    const number = (value) => value.toFixed(3);

    const request = async (url) => {
        for (let attempt = 1; ; attempt++) {
            try {
                const response = await fetch(url, { cache: 'no-store', headers: { Accept: 'application/json' } });
                if (response.status === 401 || response.status === 419) {
                    throw Object.assign(new Error('You were signed out. Sign in again, then try once more.'), { final: true });
                }
                if (! response.ok) {
                    throw new Error(`The server answered with an error (${response.status}).`);
                }
                return response;
            } catch (error) {
                if (error.final || attempt === 3) {
                    throw error;
                }
                await new Promise((resolve) => setTimeout(resolve, attempt * 1500));
            }
        }
    };

    const deflate = async (bytes) => new Uint8Array(await new Response(new Blob([bytes]).stream().pipeThrough(new CompressionStream('deflate'))).arrayBuffer());

    const loadFonts = async () => {
        const failed = 'The Camp ID fonts could not be loaded. Check the internet connection.';

        if (! document.querySelector(`link[href="${FONTS}"]`)) {
            await new Promise((resolve, reject) => {
                const link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = FONTS;
                link.onload = resolve;
                link.onerror = () => {
                    link.remove();
                    reject(new Error(failed));
                };
                document.head.append(link);
            });
        }

        for (const font of ['700 20px Cinzel', "800 20px 'Public Sans'"]) {
            const faces = await document.fonts.load(font, 'A').catch(() => []);
            if (faces.length === 0) {
                throw new Error(failed);
            }
        }
    };

    const loadArt = async (url) => {
        const bytes = new Uint8Array(await (await request(url)).arrayBuffer());
        const bitmap = await createImageBitmap(new Blob([bytes], { type: 'image/jpeg' }));

        return { bytes, width: bitmap.width, height: bitmap.height };
    };

    const canvasFor = (width, height) => {
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(width * PX);
        canvas.height = Math.round(height * PX);

        return [canvas, canvas.getContext('2d', { willReadFrequently: true })];
    };

    /* One byte per pixel: channel 0 is red, 3 is opacity. */
    const channel = async (canvas, context, offset) => {
        const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
        const bytes = new Uint8Array(canvas.width * canvas.height);
        for (let index = 0; index < bytes.length; index++) {
            bytes[index] = pixels[index * 4 + offset];
        }

        return { width: canvas.width, height: canvas.height, data: await deflate(bytes) };
    };

    /* The text as an opacity mask, shrunk until it fits its line. */
    const textMask = async (text, line) => {
        const [canvas, context] = canvasFor(line.width, line.height);
        const label = text.toLocaleUpperCase();
        let size = line.size * PX;

        const setFont = () => {
            context.font = `${line.weight} ${size}px ${line.family}`;
            if ('letterSpacing' in context) {
                context.letterSpacing = `${line.spacing * size}px`;
            }
        };

        await document.fonts.load(`${line.weight} ${size}px ${line.family}`, label);
        setFont();
        const width = context.measureText(label).width;
        if (width > canvas.width) {
            size *= (canvas.width / width) * .995;
            setFont();
        }

        const metrics = context.measureText(label);
        context.textAlign = 'center';
        context.fillText(label, canvas.width / 2, canvas.height / 2 + (metrics.fontBoundingBoxAscent - metrics.fontBoundingBoxDescent) / 2);

        return channel(canvas, context, 3);
    };

    const qrPixels = async (svg) => {
        const image = new Image();
        image.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
        await image.decode();

        const [canvas, context] = canvasFor(QR.size, QR.size);
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(image, 0, 0, canvas.width, canvas.height);

        return channel(canvas, context, 0);
    };

    const rgb = (colour) => {
        const context = document.createElement('canvas').getContext('2d');
        context.fillStyle = colour;
        context.fillRect(0, 0, 1, 1);

        return new Uint8Array(context.getImageData(0, 0, 1, 1).data.slice(0, 3));
    };

    class Pdf {
        constructor() {
            this.objects = [null, null];
            this.pages = [];
        }

        add(dictionary, stream = null) {
            this.objects.push({ dictionary, stream });

            return this.objects.length;
        }

        image(width, height, colourSpace, data, extra) {
            return this.add(`/Type /XObject /Subtype /Image /Width ${width} /Height ${height} /ColorSpace /${colourSpace} /BitsPerComponent 8 ${extra}`, data);
        }

        jpeg(art) {
            return this.image(art.width, art.height, 'DeviceRGB', art.bytes, '/Filter /DCTDecode');
        }

        grey(picture) {
            return this.image(picture.width, picture.height, 'DeviceGray', picture.data, '/Filter /FlateDecode');
        }

        /* One pixel of colour, shaped by the text mask. */
        text(mask, colour) {
            return this.image(1, 1, 'DeviceRGB', rgb(colour), `/SMask ${this.grey(mask)} 0 R`);
        }

        page(content, images) {
            const body = this.add('', encoder.encode(content));
            const names = [...new Set(images)].map((id) => `/I${id} ${id} 0 R`).join(' ');
            this.pages.push(this.add(`/Type /Page /Parent 2 0 R /MediaBox [0 0 ${number(210 * PT)} ${number(297 * PT)}] /Resources << /XObject << ${names} >> /ExtGState << /Cut << /CA .55 >> >> >> /Contents ${body} 0 R`));
        }

        build() {
            this.objects[0] = { dictionary: '/Type /Catalog /Pages 2 0 R', stream: null };
            this.objects[1] = { dictionary: `/Type /Pages /Count ${this.pages.length} /Kids [${this.pages.map((id) => `${id} 0 R`).join(' ')}]`, stream: null };

            const parts = [];
            const offsets = [];
            let length = 0;
            const write = (part) => {
                const bytes = typeof part === 'string' ? encoder.encode(part) : part;
                parts.push(bytes);
                length += bytes.length;
            };

            write('%PDF-1.4\n');
            write(new Uint8Array([37, 226, 227, 207, 211, 10]));
            this.objects.forEach(({ dictionary, stream }, index) => {
                offsets.push(length);
                write(`${index + 1} 0 obj\n<< ${dictionary}${stream ? ` /Length ${stream.length}` : ''} >>\n`);
                if (stream) {
                    write('stream\n');
                    write(stream);
                    write('\nendstream\n');
                }
                write('endobj\n');
            });

            const start = length;
            write(`xref\n0 ${this.objects.length + 1}\n0000000000 65535 f \n${offsets.map((offset) => `${String(offset).padStart(10, '0')} 00000 n \n`).join('')}`);
            write(`trailer\n<< /Size ${this.objects.length + 1} /Root 1 0 R >>\nstartxref\n${start}\n%%EOF\n`);

            const result = new Uint8Array(length);
            let position = 0;
            for (const part of parts) {
                result.set(part, position);
                position += part.length;
            }

            return result;
        }
    }

    const churchPdf = async (church, cards, art) => {
        const pdf = new Pdf();
        const front = pdf.jpeg(art.front);
        const back = pdf.jpeg(art.back);
        const circuit = pdf.text(await textMask(church.circuit, CIRCUIT), church.colour);

        for (let first = 0; first < cards.length; first += 4) {
            const sides = { front: { content: '', images: [] }, back: { content: '', images: [] } };

            for (const [index, card] of cards.slice(first, first + 4).entries()) {
                const y = Math.floor(index / 2) * CARD.height;
                const column = index % 2;

                // Each row of the backs is reversed so a double-sided print lines up with the fronts.
                for (const [name, position] of [['front', column], ['back', 1 - column]]) {
                    const side = sides[name];
                    const x = position * CARD.width;
                    const box = (left, top, width, height) => [width * PT, height * PT, (x + left) * PT, (297 - y - top - height) * PT].map(number);
                    const draw = (id, ...area) => {
                        const [width, height, left, bottom] = box(...area);
                        side.content += `q ${width} 0 0 ${height} ${left} ${bottom} cm /I${id} Do Q\n`;
                        side.images.push(id);
                    };
                    const rectangle = (...area) => {
                        const [width, height, left, bottom] = box(...area);

                        return `${left} ${bottom} ${width} ${height} re`;
                    };
                    const drawLine = (id, line) => draw(id, line.left, line.centre - line.height / 2, line.width, line.height);

                    if (name === 'front') {
                        draw(front, 0, 0, CARD.width, CARD.height);
                        drawLine(pdf.text(await textMask(card.first_name, NAME), NAME.colour), NAME);
                        drawLine(circuit, CIRCUIT);
                    } else {
                        draw(back, 0, 0, CARD.width, CARD.height);
                        side.content += `q 1 1 1 rg ${rectangle(QR_BOX.left, QR_BOX.top, QR_BOX.width, QR_BOX.height)} f Q\n`;
                        draw(pdf.grey(await qrPixels(card.qr)), QR.left, QR.top, QR.size, QR.size);
                        drawLine(pdf.text(await textMask(card.first_name, QR_NAME), QR_NAME.colour), QR_NAME);
                    }

                    side.content += `q /Cut gs 1 1 1 RG ${number(.2 * PT)} w [${number(.6 * PT)} ${number(.4 * PT)}] 0 d ${rectangle(.1, .1, CARD.width - .2, CARD.height - .2)} S Q\n`;
                }
            }

            pdf.page(sides.front.content, sides.front.images);
            pdf.page(sides.back.content, sides.back.images);
        }

        return pdf.build();
    };

    const CRC_TABLE = Uint32Array.from({ length: 256 }, (_, value) => {
        for (let bit = 0; bit < 8; bit++) {
            value = value & 1 ? 0xEDB88320 ^ (value >>> 1) : value >>> 1;
        }

        return value >>> 0;
    });

    const crc32 = (bytes) => {
        let crc = 0xFFFFFFFF;
        for (let index = 0; index < bytes.length; index++) {
            crc = CRC_TABLE[(crc ^ bytes[index]) & 255] ^ (crc >>> 8);
        }

        return (crc ^ 0xFFFFFFFF) >>> 0;
    };

    /* A ZIP without compression, since the PDFs are already compressed. */
    class Zip {
        constructor() {
            const now = new Date();
            this.parts = [];
            this.directory = [];
            this.count = 0;
            this.offset = 0;
            this.time = (now.getHours() << 11) | (now.getMinutes() << 5) | (now.getSeconds() >> 1);
            this.date = ((now.getFullYear() - 1980) << 9) | ((now.getMonth() + 1) << 5) | now.getDate();
        }

        /* Little-endian [value, bytes] pairs. */
        record(fields) {
            const view = new DataView(new ArrayBuffer(fields.reduce((total, [, size]) => total + size, 0)));
            let position = 0;
            for (const [value, size] of fields) {
                if (size === 4) {
                    view.setUint32(position, value, true);
                } else {
                    view.setUint16(position, value, true);
                }
                position += size;
            }

            return new Uint8Array(view.buffer);
        }

        add(path, bytes) {
            const name = encoder.encode(path);
            const shared = [[20, 2], [0x0800, 2], [0, 2], [this.time, 2], [this.date, 2], [crc32(bytes), 4], [bytes.length, 4], [bytes.length, 4], [name.length, 2], [0, 2]];
            const header = this.record([[0x04034b50, 4], ...shared]);

            this.parts.push(new Blob([header, name, bytes]));
            this.directory.push(this.record([[0x02014b50, 4], [20, 2], ...shared, [0, 2], [0, 2], [0, 2], [0, 4], [this.offset, 4]]), name);
            this.offset += header.length + name.length + bytes.length;
            this.count++;
        }

        build() {
            const size = this.directory.reduce((total, part) => total + part.length, 0);
            const end = this.record([[0x06054b50, 4], [0, 2], [0, 2], [this.count, 2], [this.count, 2], [size, 4], [this.offset, 4], [0, 2]]);

            return new Blob([...this.parts, ...this.directory, end], { type: 'application/zip' });
        }
    }

    const warnBeforeLeaving = (event) => event.preventDefault();

    button.addEventListener('click', async () => {
        button.disabled = true;
        status.className = 'mb-0 mt-3';
        status.textContent = 'Getting ready…';
        window.addEventListener('beforeunload', warnBeforeLeaving);

        try {
            if (typeof CompressionStream === 'undefined') {
                throw new Error('This browser is too old. Use an up-to-date Chrome, Edge or Firefox.');
            }

            const { filename, churches } = await (await request(button.dataset.url)).json();
            if (churches.length === 0) {
                throw new Error('Nobody is registered for the current camp yet.');
            }

            const [front, back] = await Promise.all([loadArt(button.dataset.front), loadArt(button.dataset.back), loadFonts()]);
            const zip = new Zip();
            let total = 0;

            for (const [index, church] of churches.entries()) {
                status.textContent = `Making PDF ${index + 1} of ${churches.length}: ${church.name}. Keep this page open.`;
                const { cards } = await (await request(`${button.dataset.url}/${church.id}`)).json();
                if (cards.length > 0) {
                    zip.add(church.path, await churchPdf(church, cards, { front, back }));
                    total += cards.length;
                }
            }

            const url = URL.createObjectURL(zip.build());
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 60000);

            status.classList.add('text-success');
            status.textContent = `Downloaded ${total} Camp IDs in ${zip.count} PDFs. Nothing was marked as printed.`;
        } catch (error) {
            status.classList.add('text-danger');
            status.textContent = `The download stopped. ${error.message} Nothing was marked as printed.`;
        } finally {
            button.disabled = false;
            window.removeEventListener('beforeunload', warnBeforeLeaving);
        }
    });
})();
