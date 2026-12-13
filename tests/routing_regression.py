"""Run the original dispatch scenarios in an isolated database."""
import json
import os
from pathlib import Path
import secrets
from smoke import Client, ORIGIN, owner_token
import routing_inputs
import combined_courier_stops

if __name__=="__main__":
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner,courier,buyer=Client(),Client(),Client()
    password=secrets.token_urlsafe(27)
    email=owner.register("Лаборатория",owner_token(),password)
    clinic=owner.request("clinic",dict(name="Клиника"))["id"]
    clinic_email=buyer.register("QA клиника",owner.request("invite",dict(id=clinic))["token"],password)
    courier_email=courier.register("QA курьер",owner.request("invite-courier",{})["token"],password)
    path=Path("server/private/browser-fixture.json")
    with path.open("x") as stream:
        json.dump(dict(email=email,clinic_email=clinic_email,courier_email=courier_email,password=password),stream)
    try:
        combined_courier_stops.main()
        routing_inputs.main()
    finally:
        path.unlink()
