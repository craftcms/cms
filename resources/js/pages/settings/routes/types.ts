export type RouteUriPart = string | [string, string];

export interface RouteData extends CraftCms.Cms.Route.Data.Route {
  uriParts: Array<RouteUriPart>;
  uriDisplayHtml: string;
}

export interface RouteIndexData extends Omit<RouteData, 'siteUid'> {
  siteName: string;
}

export interface RouteFormData {
  uri: string;
  destination: string;
  siteUid: string;
  redirect?: string;
}
