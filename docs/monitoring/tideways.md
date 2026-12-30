# Monitoring with Tideways

To use [Tideways](https://tideways.com/?ref=bref) with Bref, we first need to [create a Tideways account](https://app.tideways.io/register/).

The Tideways PHP extension and the Tideways daemon are included in Bref runtimes. Setting the `TIDEWAYS_APIKEY` environment variable enables the extension and runs the daemon in Lambda, next to PHP:

```yml filename="serverless.yml"
provider:
    # ...
    environment:
        # Read about setting secrets in serverless.yml: https://bref.sh/docs/environment/variables#secrets
        TIDEWAYS_APIKEY: '...'
        # Name of the service in the Tideways UI
        # https://support.tideways.com/documentation/setup/configuration/services.html
        TIDEWAYS_SERVICE: ${self:service}
        # Environment in the Tideways UI (default: production)
        TIDEWAYS_ENVIRONMENT: ${sls:stage}
        # 10% sample rate for the example, adjust to your needs
        # https://support.tideways.com/documentation/setup/configuration/sampling.html
        TIDEWAYS_TRACE_SAMPLE_RATE: 10
```

Redeploy the application, with `bref deploy` (Bref Cloud) or `serverless deploy` (Serverless CLI). Metrics for your application should then show up in Tideways.

Some things to know:

- The daemon sends data to tideways.com: functions in a VPC need internet access (a [NAT](/docs/environment/database#vpc-databases-private-network)).
- All the execution environments of a Lambda function show up as one server in Tideways, named after the function.
- It requires the latest version of the `bref/bref` package.

## Running the daemon on EC2

Instead of running the daemon in Lambda, the daemon can run on an EC2 instance in a VPC, with the PHP extension sending its data there:

- the Tideways PHP extension must be added to the PHP application running on Lambda
- the Tideways daemon must be started in an EC2 server instance

Indeed, the PHP extension runs in the same process as the PHP application and collects traces and advanced metrics. It then sends this data to a Tideways daemon, that will collect it and forward it to tideways.com. That ensures the PHP extension does not add latency to the PHP application.

![](./tideways-schema.svg)

The connection between the PHP extension and the daemon needs to be secured. This is why the PHP lambda and the EC2 instance need to run in a VPC (virtual private network), and the EC2 instance should only be reachable from inside the VPC.

### Complete example

The sections below describe how to set up the daemon and PHP extension manually.

Alternatively, you can have a look at a complete and deployable example: [github.com/tideways/bref-tideways-example](https://github.com/tideways/bref-tideways-example). In this example, we deploy the PHP application, the VPC and the daemon in one command via `serverless.yml`.

### Setting up the daemon

Assuming we already have a VPC set up (the [serverless-vpc-plugin](https://github.com/smoketurner/serverless-vpc-plugin) is a good solution to create one), the daemon must be started in the VPC.

1. Open the [Launch instance panel in EC2](https://console.aws.amazon.com/ec2/home#LaunchInstances:)
1. Make sure you are in the correct AWS region
1. Search for `tideways-daemon` in the Community AMI (Amazon Machine Image) catalog
    - If you want more details, [learn more about the Tideways AMI](https://github.com/tideways/tideways-daemon-ami#readme)
1. Select a small instance type like `t3.micro`, it will do the job here
1. Optionally select/create an SSH key pair if you want to SSH into the server later
1. Edit "Network Settings":
    - Select your VPC
    - Select a subnet with outgoing internet access (the daemon needs to reach tideways.io)
        - If you created the VPC, it is usually called a "public" subnet
        - If you are using the default VPC (created by AWS), you can pick any subnet
    - Enable "Auto-assign public IP"
    - Add a "Security group rule" that only allows Lambda functions:
        - Type: "Custom TCP"
        - Port range: `9135` (the port Tideways uses)
        - Source type: "Custom"
        - Source: select the security group used by your AWS Lambda functions (usually called the "AppSecurityGroup" or similar)
1. You can leave the rest of the default settings and create the EC2 instance

Once the daemon has started, copy its "Private IP DNS name", we will use it to configure the PHP application.

### Setting up the PHP application

The Tideways PHP extension is included in Bref runtimes, disabled by default. Enable it in `php/conf.d/php.ini`:

```ini filename="php/conf.d/php.ini"
extension=tideways
```

Next, we can configure the Tideways extension via environment variables (setting `TIDEWAYS_CONNECTION` keeps Bref from running the daemon in Lambda):

```yml
provider:
    # ...
    environment:
        # Set your Tideways API key here
        # Read about setting secrets in serverless.yml: https://bref.sh/docs/environment/variables.html#secrets
        TIDEWAYS_APIKEY: '...'
        # Name of the service, used in the Tideways UI
        # https://support.tideways.com/documentation/setup/configuration/services.html
        TIDEWAYS_SERVICE: ${self:service}
        # We point the PHP extension to the Tideways daemon EC2 server
        # Edit the value to use the "Private IP DNS name" of the daemon server
        TIDEWAYS_CONNECTION: 'tcp://<daemon-private-domain-name>:9135'
        # 10% sample rate for the example, adjust to your needs
        # https://support.tideways.com/documentation/setup/configuration/sampling.html
        TIDEWAYS_TRACE_SAMPLE_RATE: 10
```

> **Note**:
>
> The `TIDEWAYS_CONNECTION` variable should contain the "Private IP DNS name" of the Tideways daemon (for example `tcp://ip-172-31-4-74.eu-west-1.compute.internal:9135`). This is the value you retrieved in the previous section.

Don't forget to redeploy the application, with `bref deploy` (Bref Cloud) or `serverless deploy` (Serverless CLI):

```bash
# Bref Cloud
bref deploy

# Serverless CLI
serverless deploy
```

Metrics for your application should now show up in Tideways.
