import * as maplibregl from 'maplibre-gl';
import type { StyleSpecification } from 'maplibre-gl';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import 'maplibre-gl/dist/maplibre-gl.css';
import { useState } from 'react';

maplibregl.setWorkerUrl(workerUrl);

export default maplibregl;

/**
 * The OpenFreeMap basemap and its offline fallback (frontend.md, "The map"): when the basemap fails the muted
 * background alone keeps local boundaries drawn; when the renderer fails (WebGL, GPU, worker) the map gives up.
 */
export function useBasemap(background: string) {
    const [plain, setPlain] = useState(false);
    const [fatal, setFatal] = useState(false);
    const mapStyle: string | StyleSpecification = plain
        ? {
              version: 8,
              sources: {},
              layers: [
                  {
                      id: 'background',
                      type: 'background',
                      paint: { 'background-color': background },
                  },
              ],
          }
        : 'https://tiles.openfreemap.org/styles/positron';
    const onError = ({ error }: { error: Error }) => {
        if (
            /webgl|context lost|context creation|gpu|worker failed/i.test(
                error.message,
            )
        )
            setFatal(true);
        else setPlain(true);
    };

    return { mapStyle, plain, fatal, setFatal, onError };
}
