# Public event directory

This optional service searches a configured list of Planify instances on demand.
No directory is deployed or configured by default. An instance administrator
must set `EVENT_DISCOVERY_PUBLISHING_ENABLED=true` to expose its public feed;
eligible existing and new events are included by default. Event editors can
turn off public discovery for an individual event.

The feed excludes password-protected, unlisted, deleted and past one-off
events. Weekly recurring events show their next occurrence in the event's
local time zone. It publishes the event name,
time, public link, venue city, region, country and coordinates, but no street
address. The directory does not retain event data: opt-outs and deletions
disappear on the next successful search. If an instance is unavailable, the
response reports it and omits that instance's results.

Build and run the directory:

```sh
docker build -t planify-directory services/event-directory
docker run -p 8080:8080 \
  -e DIRECTORY_SOURCES=https://events.example.com/api/discovery/events \
  planify-directory
```

For the combined directory and administrator licensing deployment, see
[`../license-portal/README.md`](../license-portal/README.md).

`DIRECTORY_SOURCES` accepts a comma-separated list of up to 20 trusted HTTPS
feeds. Only the operator can configure sources; never expose configuration to
untrusted users. Sources may resolve to private network addresses, so operators
should also restrict outbound network access where necessary. Each source is
limited to 50 pages of 100 events. Search returns at most 100 results and
reports unavailable sources and truncation in `meta`. The `/health` endpoint
only confirms that the service is running.

Use an HTTPS reverse proxy for public deployment. Disable proxy access logging
of query strings: location searches send latitude and longitude to the
directory, though never to the source instances. The iOS app uses
`https://directory.planifyproject.com`, which requires DNS, HTTPS and a reverse
proxy to this service before discovery works. It does not expose a directory
address setting. Location is not requested automatically. Live queries depend on
the availability and responsiveness of the configured instances.
