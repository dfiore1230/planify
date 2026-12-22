FROM golang:1.24-alpine AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY main.go ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /license-portal .

FROM alpine:3.21
RUN adduser -D -u 10001 portal
USER portal
COPY --from=build /license-portal /license-portal
EXPOSE 8081
ENTRYPOINT ["/license-portal"]
