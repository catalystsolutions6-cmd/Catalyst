import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  // Photo clean-up runs an ONNX model with sharp on the server; keep these as plain Node packages.
  serverExternalPackages: ["onnxruntime-web", "sharp"],
  outputFileTracingIncludes: {
    "/api/shop/uploads/clean": [
      "./node_modules/@rmbg/model-silueta/*.onnx",
      "./node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.wasm",
      "./node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.mjs",
    ],
  },
};

export default nextConfig;
