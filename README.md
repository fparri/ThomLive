# ThomLive

**Find more comfortable places when the heat becomes intense.**

[Open ThomLive](https://www.fabioparri.it/apps/thomlive/)

ThomLive is a web app that helps you discover nearby towns and smaller settlements where hot weather may be more bearable. It compares temperature, humidity, wind, cloud cover and precipitation to identify more favourable weather conditions, both now and over the next 24 hours.

There is no need to download an app from an app store. ThomLive runs directly in your smartphone, tablet or desktop browser and can be installed on your device as a Progressive Web App (PWA).

## Getting started

1. Search for a location or select **Use current location**, granting your browser permission to access your location.
2. Choose a search radius of **20, 40 or 70 km**.
3. Explore the weather conditions at your starting location and the ranking of nearby municipalities.
4. Select a municipality or smaller settlement to explore its forecast, locate it on the map or get directions.

You can refresh the live results or use the share button to share your search.

## Main features

### Weather at your starting location

The weather overview displays conditions at your selected location independently of the municipality ranking. Open the starting location's weather details to explore hourly forecasts and see how thermal discomfort may change.

### Heat relief ranking

Municipalities are compared using the ThomLive Index. Three ranking modes are available:

| Mode | What it shows |
| --- | --- |
| **All** | The municipalities analysed, ranked according to current conditions. |
| **Good now** | Locations that meet the app's criteria for favourable current conditions. |
| **Best 24h** | Locations offering more consistently comfortable conditions over the next 24 hours. |

Each municipality card displays the available weather information, its score, the straight-line distance from your starting location and favourable time windows.

### Interactive map

The map helps you identify areas with more favourable conditions and areas experiencing greater thermal discomfort. Use the map filters to switch between relief areas, heat and all results. The map button on a location card focuses the map on that location, while the directions button helps you find your way there.

### 24-hour forecasts

Open the hourly forecast for a municipality or the 24-hour outlook for a smaller settlement to see how the Thom Index is expected to change. Each coloured dot represents one hour. Select a dot to read the corresponding details.

The app identifies favourable hours using a Thom Index below 23.9. This does not guarantee suitable conditions for every outdoor activity: consider rain, wind and your individual circumstances as well.

### Villages, hamlets and smaller settlements

The centre of a municipality does not necessarily represent the weather conditions across its entire territory. A hillside or mountain village, for example, may have a different local climate.

Open the settlements section of a municipality to discover mapped locations with comparable or better conditions according to the selected ranking mode.

ThomLive also automatically looks for smaller settlements with a ThomLive Index at least **10 points higher than the best-ranked municipality**. When suitable locations are found, the app displays up to three results, avoiding nearly identical locations within the same municipality. If none meets the threshold, the section remains hidden.

A higher score does not necessarily mean a lower temperature: wind, humidity, cloud cover and the likelihood of rain may also influence the result.

### Webcams

When the service and images are available, municipality details may include nearby webcams, allowing you to see visible local conditions. Webcam images are not a substitute for weather forecasts.

## Understanding the two indices

### The Thom Index: how uncomfortable is the heat?

The Thom thermal discomfort index combines air temperature and relative humidity. At the same temperature, higher humidity can increase thermal discomfort.

The app's legend distinguishes five levels:

| Thom Index | Level |
| --- | --- |
| Below 21 | Comfort |
| 21 to 23.9 | Mild discomfort |
| 24 to 26.9 | Moderate discomfort |
| 27 to 28.9 | High discomfort |
| 29 and above | Very high discomfort |

These categories are indicative and reflect the app's legend. In general, lower values indicate less heat-related thermal discomfort.

### The ThomLive Index: where are conditions more favourable?

The ThomLive Index is a proprietary comparative score ranging from **0 to 100**. It takes into account the Thom Index, apparent temperature, wind, cloud cover and precipitation probability, when available.

A higher score indicates more favourable conditions according to the app's criteria. It is not a temperature, a safety percentage or a medical assessment.

Select **Why this score?** to explore the factors, bonuses and penalties behind the result.

The **Best 24h** score takes into account average comfort over the forecast period, the number of favourable hours and the conditions during the least comfortable hour. It should be compared with other scores covering the same period, rather than directly with current-condition scores.

## When might relief return?

If you open a location's weather details and the available forecast for the next 24 hours contains no Thom Index value below 21, ThomLive can explore possible weather developments over the following days, within a total forecast horizon of approximately seven days.

This feature is available in the details of your starting location, municipalities and smaller settlements. It is only activated when you open the relevant details and sufficient forecast data is available.

### How ensemble forecasting works

ThomLive uses the Open-Meteo Ensemble API and the DWD ICON EPS seamless model. An ensemble consists of multiple weather scenarios, known as *members*, produced by the same forecasting system.

For each scenario, the app looks beyond the initial 24 hours for a period of at least **two consecutive hours with a Thom Index below 21**.

The result distinguishes between:

- **Agreement on the return of relief:** how many members forecast at least one qualifying period below the threshold.
- **Timing agreement:** how many members place the start of that period within the same 12-hour window.
- **Most widely supported window:** the period in which the largest number of favourable scenarios are concentrated.
- **Earliest possibility:** the earliest return below the threshold predicted by at least one member.

For example, if 28 out of 40 members forecast a return below the threshold, the agreement is 70%. This does not mean they all predict relief on the same day, nor does it represent a scientifically calibrated 70% probability.

### Interpreting the signal

| Share of favourable members | Interpretation |
| --- | --- |
| 0% | No signal at present |
| Above 0% and below 25% | Weak signal |
| 25% to below 50% | Emerging signal |
| 50% to below 70% | Possible return of relief |
| 70% and above | Widespread signal |

Even weak signals are displayed, with appropriate caution. The absence of a signal does not establish that hot conditions will definitely persist throughout the forecast period.

When genuinely distinct and comparable previous forecasts are available, ThomLive also indicates whether the signal is **strengthening**, **broadly stable** or **weakening**. Simply refreshing cached data does not count as a new forecast.

## Installing ThomLive on your device

- **Android:** open ThomLive in your browser and select the install option, if available, or look for it in the browser menu.
- **iPhone and iPad:** open ThomLive in Safari, tap **Share**, then select **Add to Home Screen**.
- **Desktop:** use the installation option provided by a compatible browser.

When a new version becomes available, the app may display an update notification with an update button.

ThomLive is available in English, Italian, French, German, Spanish, Portuguese and Greek.

## Connectivity, saved data and privacy

An internet connection is required to retrieve new forecasts, rankings and ensemble data. When offline, the app may reopen its interface and display previously saved results matching the requested location and search radius. Saved data is not an up-to-date forecast: always check the displayed timestamp.

Geolocation is optional. You can search for a location manually without granting access to your device's position. Searches based on your device's precise location are not retained in the browser's persistent cache. Coordinates required to provide the service are nevertheless processed to retrieve weather and geographical data; geographical queries are sent to the selected mapping providers.

If geographical services are temporarily unavailable, weather information for your starting location can remain accessible, provided the weather service is working. When available, the ranking retry button allows you to try again without reloading everything.

## Data sources and limitations

- [OpenStreetMap](https://www.openstreetmap.org/copyright) — geographical and mapping data. © OpenStreetMap contributors.
- [Overpass API](https://wiki.openstreetmap.org/wiki/Overpass_API) — discovery of municipalities and mapped settlements.
- [Open-Meteo](https://open-meteo.com/) — weather conditions and forecasts.
- [Open-Meteo Ensemble API](https://open-meteo.com/en/docs/ensemble-api) — ensemble forecast scenarios.
- [Windy Webcams](https://www.windy.com/) — webcam imagery, when available and enabled.

Forecasts are model-based estimates, not guaranteed on-site measurements. Municipal weather data refers to a representative point, preferably the administrative centre, and does not necessarily describe every part of the municipality. Displayed distances are straight-line distances, not travel times. Settlement coverage depends on the geographical data available in OpenStreetMap. Rankings may cover only a subset of the locations identified, especially in densely populated areas. External services may occasionally be unavailable.

**ThomLive is an informational and comparative tool, not a weather warning service or a medical device.** A high score or a Thom Index below 21 does not guarantee safe conditions for every individual. During periods of intense heat, consult official weather warnings and follow the advice of the relevant authorities.

---

[Open ThomLive](https://www.fabioparri.it/apps/thomlive/) · [Source code and issue tracker on GitHub](https://github.com/fparri/ThomLive)
