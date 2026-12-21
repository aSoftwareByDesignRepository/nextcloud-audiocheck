// @ts-check
/**
 * Minimal PNG decoder for capture sanity: a screenshot is only "sane" if it
 * actually contains rendered content. The family gate can prove a file is a
 * real PNG > 4 KiB, but a solid-colour frame of an error page passes that
 * too. This inflates the IDAT scanlines (8-bit, non-interlaced RGB/RGBA/gray)
 * and reports how varied the pixels are.
 */
const zlib = require('zlib');

const PNG_MAGIC = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);

/** @param {Buffer} buf */
function decodePng(buf) {
	if (!buf.subarray(0, 8).equals(PNG_MAGIC)) {
		throw new Error('not a PNG');
	}
	let off = 8;
	let width = 0;
	let height = 0;
	let bitDepth = 0;
	let colorType = 0;
	let interlace = 0;
	const idat = [];
	while (off < buf.length) {
		const len = buf.readUInt32BE(off);
		const type = buf.toString('ascii', off + 4, off + 8);
		const data = buf.subarray(off + 8, off + 8 + len);
		if (type === 'IHDR') {
			width = data.readUInt32BE(0);
			height = data.readUInt32BE(4);
			bitDepth = data[8];
			colorType = data[9];
			interlace = data[12];
		} else if (type === 'IDAT') {
			idat.push(data);
		} else if (type === 'IEND') {
			break;
		}
		off += 12 + len;
	}
	if (bitDepth !== 8 || interlace !== 0 || ![0, 2, 6].includes(colorType)) {
		throw new Error(`unsupported PNG (depth ${bitDepth}, color ${colorType}, interlace ${interlace})`);
	}
	const channels = colorType === 6 ? 4 : colorType === 2 ? 3 : 1;
	const raw = zlib.inflateSync(Buffer.concat(idat));
	const stride = width * channels;
	const out = Buffer.alloc(stride * height);
	let pos = 0;
	for (let y = 0; y < height; y += 1) {
		const filter = raw[pos];
		pos += 1;
		const rowStart = y * stride;
		for (let x = 0; x < stride; x += 1) {
			const cur = raw[pos + x];
			const left = x >= channels ? out[rowStart + x - channels] : 0;
			const up = y > 0 ? out[rowStart - stride + x] : 0;
			const upLeft = y > 0 && x >= channels ? out[rowStart - stride + x - channels] : 0;
			let value;
			switch (filter) {
				case 0: value = cur; break;
				case 1: value = cur + left; break;
				case 2: value = cur + up; break;
				case 3: value = cur + Math.floor((left + up) / 2); break;
				case 4: {
					const p = left + up - upLeft;
					const pa = Math.abs(p - left);
					const pb = Math.abs(p - up);
					const pc = Math.abs(p - upLeft);
					const pred = pa <= pb && pa <= pc ? left : pb <= pc ? up : upLeft;
					value = cur + pred;
					break;
				}
				default: throw new Error(`bad PNG filter ${filter}`);
			}
			out[rowStart + x] = value & 0xff;
		}
		pos += stride;
	}
	return { width, height, channels, pixels: out };
}

/**
 * @param {Buffer} buf
 * @returns {{width: number, height: number, uniqueColors: number, changedFraction: number, sane: boolean}}
 */
function pngStats(buf) {
	const { width, height, channels, pixels } = decodePng(buf);
	const colors = new Set();
	const first = [pixels[0], pixels[1], pixels[2]];
	let changed = 0;
	let total = 0;
	const stepPx = Math.max(1, Math.floor((width * height) / 20000));
	for (let i = 0; i < width * height; i += stepPx) {
		const o = i * channels;
		const r = pixels[o];
		const g = pixels[o + 1];
		const b = pixels[o + 2];
		if (colors.size < 10000) {
			colors.add((r << 16) | (g << 8) | b);
		}
		if (r !== first[0] || g !== first[1] || b !== first[2]) {
			changed += 1;
		}
		total += 1;
	}
	const changedFraction = total > 0 ? changed / total : 0;
	const uniqueColors = colors.size;
	return {
		width,
		height,
		uniqueColors,
		changedFraction: Math.round(changedFraction * 1000) / 1000,
		sane: uniqueColors >= 8 && changedFraction >= 0.02,
	};
}

module.exports = { decodePng, pngStats };
