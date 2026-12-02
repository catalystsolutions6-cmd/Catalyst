/**
 * Product photo clean-up, free and on our own server:
 *   1. cut the product out with the open-source "silueta" model (a small U²-Net, Apache-2.0 / MIT),
 *   2. put it on a plain white background,
 *   3. crop to the product and centre it on a fixed 1200x1200 square.
 * If the model finds no clear product, the photo is just centred on the white square uncut.
 */
import { readFile } from "fs/promises";
import path from "path";
import sharp from "sharp";
import * as ort from "onnxruntime-web";

export const OUTPUT_SIZE = 1200;
const MODEL_SIZE = 320;
const FILL = 0.86; // product takes 86% of the square, the rest is white margin

ort.env.wasm.numThreads = 1;
ort.env.wasm.proxy = false;

let session: Promise<ort.InferenceSession> | null = null;

function modelDir() {
  // turbopackIgnore keeps the bundler from tracing node_modules at build time; next.config includes these files.
  return path.join(/* turbopackIgnore: true */ process.cwd(), "node_modules", "@rmbg", "model-silueta");
}

function getSession() {
  if (!session) {
    session = (async () => {
      const parts = await Promise.all([1, 2, 3, 4, 5].map((i) => readFile(path.join(modelDir(), `silueta-${i}.onnx`))));
      return ort.InferenceSession.create(new Uint8Array(Buffer.concat(parts)));
    })();
    session.catch(() => (session = null));
  }
  return session;
}

async function productMask(rgb: Buffer, W: number, H: number): Promise<Buffer> {
  const S = MODEL_SIZE;
  const small = await sharp(rgb, { raw: { width: W, height: H, channels: 3 } }).resize(S, S, { fit: "fill" }).raw().toBuffer();
  const mean = [0.485, 0.456, 0.406];
  const std = [0.229, 0.224, 0.225];
  const input = new Float32Array(3 * S * S);
  for (let i = 0; i < S * S; i++) for (let c = 0; c < 3; c++) input[c * S * S + i] = (small[i * 3 + c] / 255 - mean[c]) / std[c];
  const s = await getSession();
  const out = await s.run({ [s.inputNames[0]]: new ort.Tensor("float32", input, [1, 3, S, S]) });
  const pred = out[s.outputNames[0]].data as Float32Array;
  let mn = Infinity;
  let mx = -Infinity;
  for (const v of pred) {
    if (v < mn) mn = v;
    if (v > mx) mx = v;
  }
  const mask = Buffer.alloc(S * S);
  for (let i = 0; i < S * S; i++) {
    // Stretch, then a soft threshold so the product is solid and the background fully white.
    const v = (pred[i] - mn) / (mx - mn || 1);
    const a = Math.min(1, Math.max(0, (v - 0.2) / 0.5));
    mask[i] = Math.round(a * a * (3 - 2 * a) * 255);
  }
  return sharp(mask, { raw: { width: S, height: S, channels: 1 } }).resize(W, H, { fit: "fill" }).extractChannel(0).raw().toBuffer();
}

export type CleanResult = { bytes: Buffer; mediaType: "image/jpeg"; backgroundRemoved: boolean };

export async function cleanProductPhoto(input: Buffer): Promise<CleanResult> {
  // Work at up to 1600px: enough detail for a 1200px result, quick to process.
  const { data: rgb, info } = await sharp(input)
    .rotate()
    .resize(1600, 1600, { fit: "inside", withoutEnlargement: true })
    .flatten({ background: "#ffffff" })
    .removeAlpha()
    .raw()
    .toBuffer({ resolveWithObject: true });
  const W = info.width;
  const H = info.height;

  let mask: Buffer | null = null;
  try {
    mask = await productMask(rgb, W, H);
  } catch (e) {
    console.error("background removal failed, using the photo as is", e);
  }

  // Bounding box of the product, and how much of the photo it covers.
  let x0 = W, y0 = H, x1 = -1, y1 = -1, solid = 0;
  if (mask) {
    for (let y = 0; y < H; y++) {
      for (let x = 0; x < W; x++) {
        if (mask[y * W + x] > 127) {
          solid++;
          if (x < x0) x0 = x;
          if (x > x1) x1 = x;
          if (y < y0) y0 = y;
          if (y > y1) y1 = y;
        }
      }
    }
  }
  const coverage = solid / (W * H);
  // No clear product (nothing found, a speck, or the whole frame): keep the photo, just square it on white.
  const usable = mask && x1 >= x0 && coverage > 0.03 && coverage < 0.97;

  let product: Buffer;
  let bw: number;
  let bh: number;
  if (usable) {
    const out = Buffer.alloc(W * H * 3);
    for (let i = 0; i < W * H; i++) {
      const a = mask![i] / 255;
      for (let c = 0; c < 3; c++) out[i * 3 + c] = Math.round(rgb[i * 3 + c] * a + 255 * (1 - a));
    }
    bw = x1 - x0 + 1;
    bh = y1 - y0 + 1;
    product = await sharp(out, { raw: { width: W, height: H, channels: 3 } }).extract({ left: x0, top: y0, width: bw, height: bh }).png().toBuffer();
  } else {
    bw = W;
    bh = H;
    product = await sharp(rgb, { raw: { width: W, height: H, channels: 3 } }).png().toBuffer();
  }

  const inner = Math.round(OUTPUT_SIZE * (usable ? FILL : 1));
  const scale = Math.min(inner / bw, inner / bh);
  const pw = Math.max(1, Math.round(bw * scale));
  const ph = Math.max(1, Math.round(bh * scale));
  const resized = await sharp(product).resize(pw, ph).png().toBuffer();
  const bytes = await sharp({ create: { width: OUTPUT_SIZE, height: OUTPUT_SIZE, channels: 3, background: "#ffffff" } })
    .composite([{ input: resized, left: Math.round((OUTPUT_SIZE - pw) / 2), top: Math.round((OUTPUT_SIZE - ph) / 2) }])
    .jpeg({ quality: 88, mozjpeg: true })
    .toBuffer();
  return { bytes, mediaType: "image/jpeg", backgroundRemoved: !!usable };
}
