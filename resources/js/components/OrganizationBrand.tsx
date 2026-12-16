export type Brand = {label:string; palette:string};
const palettes:Record<string,string> = {
  teal:'bg-teal-100 text-teal-900',
  navy:'bg-blue-100 text-blue-900',
  plum:'bg-purple-100 text-purple-900',
};

export default function OrganizationBrand({brand}: {brand:Brand}) {
  return <span className={`inline-block max-w-full break-words rounded-full px-3 py-1 text-xs font-semibold ${Object.hasOwn(palettes,brand.palette) ? palettes[brand.palette] : palettes.teal}`}>{brand.label}</span>;
}
