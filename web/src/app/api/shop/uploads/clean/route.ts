import { getShopFromRequest, jsonError } from "@/lib/auth";
import { StorageConfigError, UploadError, loadImage, saveImage, storageErrorHint } from "@/lib/uploads";
import { cleanProductPhoto } from "@/lib/cleanPhoto";

export const maxDuration = 60;
export const runtime = "nodejs";

/**
 * Body {imageUrl}: a photo returned by /api/shop/uploads.
 * Returns {url, backgroundRemoved}: a new 1200x1200 JPEG with the product centred on white.
 */
export async function POST(req: Request) {
  const shop = await getShopFromRequest(req);
  if (!shop) return jsonError("Unauthorized", 401);
  const body = await req.json().catch(() => null);
  const imageUrl = String(body?.imageUrl ?? "");
  try {
    const { bytes } = await loadImage(imageUrl);
    const cleaned = await cleanProductPhoto(bytes);
    const file = new File([new Uint8Array(cleaned.bytes)], "clean.jpg", { type: cleaned.mediaType });
    const { url } = await saveImage(file);
    return Response.json({ url, backgroundRemoved: cleaned.backgroundRemoved }, { status: 201 });
  } catch (e) {
    if (e instanceof UploadError) return jsonError(e.message, 400);
    if (e instanceof StorageConfigError) return jsonError(e.message, 503);
    console.error("photo clean-up failed", e);
    return jsonError(`Could not clean the photo (${storageErrorHint(e)})`, 502);
  }
}
